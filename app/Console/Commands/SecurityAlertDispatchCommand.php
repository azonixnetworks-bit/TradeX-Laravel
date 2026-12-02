<?php

namespace App\Console\Commands;

use App\Models\AdminUser;
use App\Models\SecurityIncident;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use Throwable;

class SecurityAlertDispatchCommand extends Command
{
    protected $signature = 'tradex:security:alerts';
    protected $description = 'Send threshold-based security incident alerts to active super administrators.';

    public function handle(): int
    {
        $recipients = AdminUser::query()
            ->where('is_active', true)
            ->whereHas('roles', fn ($roles) => $roles->where('code', 'SUPER_ADMIN')->where('is_active', true))
            ->pluck('email')->filter()->unique()->values();

        if ($recipients->isEmpty()) {
            $this->warn('No active super-administrator alert recipients.');
            return self::SUCCESS;
        }

        $sent = 0;
        SecurityIncident::query()
            ->where('status', 'OPEN')
            ->whereNull('alert_sent_at')
            ->where('occurred_at', '>=', now()->subDay())
            ->orderBy('id')
            ->limit(100)
            ->get()
            ->each(function (SecurityIncident $incident) use ($recipients, &$sent): void {
                if (! $this->shouldAlert($incident)) {
                    return;
                }

                try {
                    Mail::raw(
                        "TradeX detected a {$incident->severity} security incident.\n\n"
                        ."Event: {$incident->event_type}\n"
                        ."Summary: {$incident->summary}\n"
                        ."IP: ".($incident->ip_address ?: 'not available')."\n"
                        ."Time: {$incident->occurred_at?->toIso8601String()}\n\n"
                        ."Review: ".route('admin.security.server-status'),
                        fn ($message) => $message->to($recipients->all())->subject("[TradeX {$incident->severity}] Security incident")
                    );
                    $incident->update(['alert_sent_at' => now(), 'alert_error' => null]);
                    $sent++;
                } catch (Throwable $exception) {
                    $incident->update(['alert_error' => mb_substr($exception->getMessage(), 0, 255)]);
                }
            });

        $this->info("Security alerts dispatched: {$sent}.");
        return self::SUCCESS;
    }

    private function shouldAlert(SecurityIncident $incident): bool
    {
        if (str_starts_with($incident->event_type, 'OP_')) {
            return in_array($incident->severity, ['HIGH', 'CRITICAL'], true);
        }

        if ($incident->severity === 'CRITICAL') {
            return true;
        }

        if ($incident->severity !== 'HIGH' || ! $incident->ip_address) {
            return false;
        }

        return SecurityIncident::query()
            ->where('event_type', $incident->event_type)
            ->where('ip_address', $incident->ip_address)
            ->where('occurred_at', '>=', $incident->occurred_at->copy()->subMinutes(10))
            ->where('occurred_at', '<=', $incident->occurred_at->copy()->addMinutes(10))
            ->count() >= 5;
    }
}
