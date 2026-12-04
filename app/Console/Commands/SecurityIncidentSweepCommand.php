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
            'API_LOGIN_MULTI_ACCOUNT_ATTACK' => ['CRITICAL', 'Multiple customer accounts targeted from one IP'],
            'API_LOGIN_IP_BLOCKED' => ['HIGH', 'Blocked hostile IP attempted another customer login'],
            'API_TOTP_FAILED' => ['HIGH', 'Customer TOTP verification failed'],
            'USER_TOTP_ENABLED' => ['HIGH', 'Customer authenticator security enabled'],
            'USER_TOTP_ENABLE_FAILED' => ['HIGH', 'Customer authenticator enable verification failed'],
            'PROFILE_CONTACT_CHANGE_CONFIRMED' => ['CRITICAL', 'Customer contact information changed'],
            'PROFILE_CONTACT_CHANGE_OTP_FAILED' => ['MEDIUM', 'Customer contact-change OTP failed'],
            'PASSWORD_RECOVERY_COMPLETED' => ['HIGH', 'Customer password recovery completed'],
            'DEVICE_REGISTERED' => ['HIGH', 'New customer device registered'],
            'DEVICE_REREGISTERED' => ['HIGH', 'Customer device re-registered'],
            'DEVICE_REPLACED' => ['HIGH', 'Customer trusted device replaced'],
            'PROFILE_REMOTE_DEVICE_REVOKED' => ['HIGH', 'Customer device remotely revoked'],
            'USER_STATUS_CHANGED' => ['HIGH', 'Customer account status changed'],
            'PAYMENT_RECEIVING_ACCOUNT_CREATED' => ['CRITICAL', 'Payment receiving account created'],
            'PAYMENT_RECEIVING_ACCOUNT_UPDATED' => ['CRITICAL', 'Payment receiving account changed'],
            'SYSTEM_SETTINGS_UPDATED' => ['CRITICAL', 'System settings changed'],
            'ADMIN_ACCOUNT_ROLES_CHANGED' => ['CRITICAL', 'Administrator role assignments changed'],
            'ADMIN_ROLE_CREATED' => ['CRITICAL', 'Administrator role created'],
            'ADMIN_ROLE_UPDATED' => ['CRITICAL', 'Administrator role settings changed'],
            'ADMIN_ROLE_ENABLED' => ['CRITICAL', 'Administrator role enabled'],
            'ADMIN_ROLE_DISABLED' => ['CRITICAL', 'Administrator role disabled'],
            'ADMIN_ROLE_PERMISSIONS_CHANGED' => ['CRITICAL', 'Administrator role permissions changed'],
            'REFERRAL_CODE_PROBING' => ['CRITICAL', 'Multiple invalid referral codes probed'],
            'PAYMENT_ABUSE_ATTEMPT' => ['CRITICAL', 'Repeated rejected payment requests detected'],
            'USER_NEW_COUNTRY_LOGIN' => ['CRITICAL', 'Customer signed in from a new country'],
            'ADMIN_NEW_COUNTRY_LOGIN' => ['CRITICAL', 'Administrator signed in from a new country'],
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
