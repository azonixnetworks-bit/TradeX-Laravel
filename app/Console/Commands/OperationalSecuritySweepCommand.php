<?php

namespace App\Console\Commands;

use App\Models\SecurityIncident;
use App\Services\Admin\Security\ServerStatusService;
use Illuminate\Console\Command;

class OperationalSecuritySweepCommand extends Command
{
    protected $signature = 'tradex:security:operations';
    protected $description = 'Create or resolve operational security incidents from sanitized server status.';

    public function handle(ServerStatusService $service): int
    {
        $status = $service->snapshot();

        $this->sync(
            'OP_BACKUP_FAILURE',
            $status['backup']['status'] === 'FAIL',
            'CRITICAL',
            'Backup verification failed'
        );
        $this->sync(
            'OP_DISK_HIGH',
            $status['disk']['percent'] >= 80,
            $status['disk']['percent'] >= 90 ? 'CRITICAL' : 'HIGH',
            'Disk usage is '.$status['disk']['percent'].'%'
        );
        $sslDays = $status['ssl']['days'];
        $this->sync(
            'OP_SSL_EXPIRY',
            is_int($sslDays) && $sslDays < 14,
            is_int($sslDays) && $sslDays < 7 ? 'CRITICAL' : 'HIGH',
            'TLS certificate expires in '.($sslDays ?? 'unknown').' days'
        );
        $this->sync(
            'OP_SERVICE_DOWN',
            $status['server']['status'] === 'FAIL',
            'CRITICAL',
            $status['server']['detail']
        );
        $http = $status['server']['http'] ?? [];
        $this->sync(
            'OP_HTTP_5XX_SPIKE',
            (int) ($http['errors_5xx_today'] ?? 0) >= 20,
            'HIGH',
            'Nginx recorded '.(int) ($http['errors_5xx_today'] ?? 0).' HTTP 5xx responses today'
        );
        $this->sync(
            'OP_LARAVEL_ERRORS',
            (int) ($http['laravel_exceptions'] ?? 0) >= 10,
            'HIGH',
            'Laravel recorded '.(int) ($http['laravel_exceptions'] ?? 0).' production errors today'
        );

        $this->info('Operational security sweep completed.');
        return self::SUCCESS;
    }

    private function sync(string $eventType, bool $active, string $severity, string $summary): void
    {
        $open = SecurityIncident::query()
            ->where('event_type', $eventType)
            ->where('status', 'OPEN')
            ->first();

        if ($active && ! $open) {
            SecurityIncident::create([
                'event_type' => $eventType,
                'severity' => $severity,
                'status' => 'OPEN',
                'summary' => $summary,
                'occurred_at' => now(),
            ]);
            return;
        }

        if ($active && $open) {
            $open->update(['severity' => $severity, 'summary' => $summary]);
            return;
        }

        if (! $active && $open) {
            $open->update(['status' => 'RESOLVED', 'resolved_at' => now()]);
        }
    }
}
