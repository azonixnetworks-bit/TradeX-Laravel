<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\SecurityIncident;
use Illuminate\Console\Command;

class SecurityIncidentSweepCommand extends Command
{
    protected $signature = 'tradex:security:incidents {--hours=24}';
    protected $description = 'Create idempotent security incidents from sanitized audit events.';

    public function handle(): int
    {
        $actions = [
            'ADMIN_LOGIN_FAILED' => ['HIGH', 'Admin login failed'],
            'ADMIN_TOTP_LOGIN_FAILED' => ['HIGH', 'Admin TOTP verification failed'],
            'ADMIN_DEVICE_LOGIN_BLOCKED' => ['CRITICAL', 'Admin device login blocked'],
            'REGISTRATION_OTP_FAILED' => ['MEDIUM', 'Registration OTP verification failed'],
            'DEVICE_REVOKED' => ['HIGH', 'Trusted device revoked'],
            'API_LOGIN_LOCKED' => ['HIGH', 'Customer login temporarily locked'],
            'API_LOGIN_BLOCKED' => ['HIGH', 'Blocked customer account login attempted'],
            'API_TOTP_FAILED' => ['HIGH', 'Customer TOTP verification failed'],
        ];
        $created = 0;

        AuditLog::query()
            ->where('created_at', '>=', now()->subHours(max(1, min(168, (int) $this->option('hours')))))
            ->whereIn('action', array_keys($actions))
            ->orderBy('id')
            ->chunkById(200, function ($events) use ($actions, &$created): void {
                foreach ($events as $event) {
                    [$severity, $summary] = $actions[$event->action];
                    $incident = SecurityIncident::firstOrCreate(
                        ['audit_log_id' => $event->id],
                        [
                            'event_type' => $event->action,
                            'severity' => $severity,
                            'status' => 'OPEN',
                            'ip_address' => $event->ip_address,
                            'summary' => $summary,
                            'occurred_at' => $event->created_at,
                        ]
                    );
                    $created += $incident->wasRecentlyCreated ? 1 : 0;
                }
            });

        $this->info("Security incident sweep complete: {$created} created.");
        return self::SUCCESS;
    }
}
