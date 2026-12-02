<?php

namespace App\Services\Admin\Security;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

class ServerStatusService
{
    public function snapshot(): array
    {
        $memory = $this->memory();
        $disk = $this->disk();
        $ssl = $this->ssl();
        $backup = $this->backup();
        $restore = $this->restoreTest();
        $server = $this->serverSnapshot();

        $checks = [
            $this->check('Application', app()->environment('production') ? 'PASS' : 'WARN', 'Environment: '.app()->environment()),
            $this->check('Maintenance mode', app()->isDownForMaintenance() ? 'FAIL' : 'PASS', app()->isDownForMaintenance() ? 'Enabled' : 'Disabled'),
            $this->check('Disk usage', $disk['percent'] >= 90 ? 'FAIL' : ($disk['percent'] >= 80 ? 'WARN' : 'PASS'), $disk['percent'].'% used'),
            $this->check('Memory usage', $memory['percent'] >= 90 ? 'FAIL' : ($memory['percent'] >= 80 ? 'WARN' : 'PASS'), $memory['percent'].'% used'),
            $this->check('TLS certificate', $ssl['status'], $ssl['detail']),
            $this->check('Latest backup', $backup['status'], $backup['detail']),
            $this->check('Monthly restore test', $restore['status'], $restore['detail']),
            $this->check('Security collector', $server['status'], $server['detail']),
        ];

        $overall = collect($checks)->contains(fn (array $check) => $check['status'] === 'FAIL')
            ? 'RED'
            : (collect($checks)->contains(fn (array $check) => $check['status'] === 'WARN') ? 'AMBER' : 'GREEN');

        return compact('overall', 'checks', 'memory', 'disk', 'ssl', 'backup', 'restore', 'server') + [
            'load' => $this->load(),
            'security' => $this->securityActivity(),
            'checked_at' => now(),
        ];
    }

    private function check(string $name, string $status, string $detail): array
    {
        return compact('name', 'status', 'detail');
    }

    private function load(): array
    {
        $values = function_exists('sys_getloadavg') ? sys_getloadavg() : false;

        return $values === false ? ['one' => null, 'five' => null, 'fifteen' => null] : [
            'one' => round((float) $values[0], 2),
            'five' => round((float) $values[1], 2),
            'fifteen' => round((float) $values[2], 2),
        ];
    }

    private function memory(): array
    {
        $values = [];
        foreach (@file('/proc/meminfo', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            if (preg_match('/^([A-Za-z_]+):\s+(\d+)/', $line, $match)) {
                $values[$match[1]] = (int) $match[2] * 1024;
            }
        }

        $total = $values['MemTotal'] ?? 0;
        $available = $values['MemAvailable'] ?? 0;
        $used = max(0, $total - $available);

        return [
            'total' => $total,
            'used' => $used,
            'percent' => $total > 0 ? (int) round($used * 100 / $total) : 0,
        ];
    }

    private function disk(): array
    {
        $total = (int) (@disk_total_space(base_path()) ?: 0);
        $free = (int) (@disk_free_space(base_path()) ?: 0);
        $used = max(0, $total - $free);

        return [
            'total' => $total,
            'used' => $used,
            'percent' => $total > 0 ? (int) round($used * 100 / $total) : 0,
        ];
    }

    private function ssl(): array
    {
        try {
            $certificate = @file_get_contents('/etc/letsencrypt/live/tradex.lk/cert.pem');

            if (! is_string($certificate)) {
                $context = stream_context_create([
                    'ssl' => [
                        'capture_peer_cert' => true,
                        'verify_peer' => true,
                        'verify_peer_name' => true,
                        'peer_name' => 'tradex.lk',
                    ],
                ]);
                $socket = @stream_socket_client(
                    'ssl://tradex.lk:443',
                    $errorNumber,
                    $errorMessage,
                    3,
                    STREAM_CLIENT_CONNECT,
                    $context
                );
                $parameters = is_resource($socket) ? stream_context_get_params($socket) : [];
                $certificate = $parameters['options']['ssl']['peer_certificate'] ?? null;
                if (is_resource($socket)) {
                    fclose($socket);
                }
            }

            $parsed = is_string($certificate) ? openssl_x509_parse($certificate) : false;
            if (is_object($certificate)) {
                $parsed = openssl_x509_parse($certificate);
            }
            $expires = is_array($parsed) && isset($parsed['validTo_time_t'])
                ? CarbonImmutable::createFromTimestamp((int) $parsed['validTo_time_t'])
                : null;
            $days = $expires === null
                ? null
                : (int) floor($expires->diffInDays(now(), false) * -1);

            if ($expires === null || $days === null) {
                return ['status' => 'WARN', 'days' => null, 'expires_at' => null, 'detail' => 'Certificate status is unavailable to the application user.'];
            }

            return [
                'status' => $days < 7 ? 'FAIL' : ($days < 14 ? 'WARN' : 'PASS'),
                'days' => $days,
                'expires_at' => $expires,
                'detail' => 'Expires in '.$days.' days ('.$expires->format('Y-m-d').').',
            ];
        } catch (Throwable) {
            return ['status' => 'WARN', 'days' => null, 'expires_at' => null, 'detail' => 'Certificate status could not be read.'];
        }
    }

    private function backup(): array
    {
        $path = '/var/lib/tradex-backup/status.json';
        $payload = is_readable($path) ? json_decode((string) @file_get_contents($path), true) : null;

        if (! is_array($payload)) {
            return ['status' => 'WARN', 'detail' => 'Backup status file is not available.', 'data' => []];
        }

        $success = ($payload['status'] ?? null) === 'success'
            && ($payload['checksum_verified'] ?? false) === true
            && ($payload['google_verified'] ?? false) === true;

        return [
            'status' => $success ? 'PASS' : 'FAIL',
            'detail' => $success ? 'Local and off-server backup verified.' : (string) ($payload['message'] ?? 'Backup verification failed.'),
            'data' => $payload,
        ];
    }

    private function securityActivity(): array
    {
        $failureActions = [
            'ADMIN_LOGIN_FAILED',
            'ADMIN_TOTP_LOGIN_FAILED',
            'ADMIN_DEVICE_LOGIN_BLOCKED',
            'REGISTRATION_OTP_FAILED',
        ];

        $query = DB::table('audit_logs')
            ->where('created_at', '>=', now()->subDay())
            ->where(function ($builder) use ($failureActions): void {
                $builder->whereIn('action', $failureActions)
                    ->orWhere('action', 'like', '%_FAILED')
                    ->orWhere('action', 'like', '%_BLOCKED');
            });

        $failures = (clone $query)->count();
        $adminFailures = (clone $query)
            ->whereIn('action', [
                'ADMIN_LOGIN_FAILED',
                'ADMIN_TOTP_LOGIN_FAILED',
                'ADMIN_DEVICE_LOGIN_BLOCKED',
            ])
            ->count();
        $otpFailures = (clone $query)
            ->where(function ($builder): void {
                $builder->where('action', 'like', '%OTP%FAILED%')
                    ->orWhere('action', 'like', '%TOTP%FAILED%');
            })
            ->count();

        $suspiciousIps = (clone $query)
            ->whereNotNull('ip_address')
            ->select('ip_address')
            ->selectRaw('COUNT(*) AS failures')
            ->groupBy('ip_address')
            ->havingRaw('COUNT(*) >= 5')
            ->orderByDesc('failures')
            ->limit(20)
            ->get();

        $recent = (clone $query)
            ->select(['action', 'ip_address', 'actor_type', 'actor_id', 'created_at'])
            ->orderByDesc('created_at')
            ->limit(20)
            ->get()
            ->map(function (object $event): object {
                $event->severity = match ($event->action) {
                    'ADMIN_DEVICE_LOGIN_BLOCKED' => 'CRITICAL',
                    'ADMIN_TOTP_LOGIN_FAILED', 'ADMIN_LOGIN_FAILED' => 'HIGH',
                    default => 'MEDIUM',
                };

                return $event;
            });

        return [
            'failures_24h' => $failures,
            'admin_failures_24h' => $adminFailures,
            'otp_failures_24h' => $otpFailures,
            'suspicious_ip_count' => $suspiciousIps->count(),
            'suspicious_ips' => $suspiciousIps,
            'recent' => $recent,
            'unresolved_incidents' => Schema::hasTable('security_incidents')
                ? DB::table('security_incidents')->where('status', 'OPEN')->count()
                : 0,
            'incidents' => Schema::hasTable('security_incidents')
                ? DB::table('security_incidents')->where('status', 'OPEN')->orderByDesc('occurred_at')->limit(20)->get()
                : collect(),
        ];
    }

    private function serverSnapshot(): array
    {
        $path = '/var/lib/tradex-security/status.json';
        $payload = is_readable($path) ? json_decode((string) @file_get_contents($path), true) : null;

        if (! is_array($payload)) {
            return [
                'status' => 'WARN',
                'detail' => 'Restricted security collector is not available.',
                'services' => [],
                'fail2ban' => ['jails' => '', 'current_bans' => 0],
                'ssh' => ['failures_24h' => 0],
                'application' => ['queue_workers' => 0, 'release' => null, 'maintenance' => false],
                'http' => ['errors_4xx_today' => 0, 'errors_5xx_today' => 0, 'laravel_exceptions' => 0],
                'generated_at' => null,
            ];
        }

        $generatedAt = isset($payload['generated_at'])
            ? CarbonImmutable::parse($payload['generated_at'])
            : null;
        $stale = $generatedAt === null || $generatedAt->lt(now()->subMinutes(5));
        $inactive = collect($payload['services'] ?? [])->contains(fn ($value) => $value !== 'active');

        return [
            'status' => $stale || $inactive ? 'FAIL' : 'PASS',
            'detail' => $stale ? 'Security snapshot is stale.' : ($inactive ? 'One or more monitored services are inactive.' : 'Restricted server snapshot is current.'),
            'services' => $payload['services'] ?? [],
            'fail2ban' => $payload['fail2ban'] ?? ['jails' => '', 'current_bans' => 0],
            'ssh' => $payload['ssh'] ?? ['failures_24h' => 0],
            'application' => $payload['application'] ?? ['queue_workers' => 0, 'release' => null, 'maintenance' => false],
            'http' => $payload['http'] ?? ['errors_4xx_today' => 0, 'errors_5xx_today' => 0, 'laravel_exceptions' => 0],
            'generated_at' => $generatedAt,
        ];
    }

    private function restoreTest(): array
    {
        $path = '/var/lib/tradex-restore-test/status.json';
        $payload = is_readable($path) ? json_decode((string) @file_get_contents($path), true) : null;

        if (! is_array($payload)) {
            return ['status' => 'WARN', 'detail' => 'No isolated restore test has completed yet.', 'data' => []];
        }

        return [
            'status' => ($payload['status'] ?? null) === 'success' ? 'PASS' : 'FAIL',
            'detail' => (string) ($payload['message'] ?? 'Restore-test status unavailable.'),
            'data' => $payload,
        ];
    }
}
