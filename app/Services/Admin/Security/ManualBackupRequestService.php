<?php

namespace App\Services\Admin\Security;

use App\Models\AdminUser;
use Illuminate\Support\Str;
use RuntimeException;

class ManualBackupRequestService
{
    public function queue(AdminUser $admin, ?string $ipAddress): string
    {
        $directory = (string) config(
            'tradex_security.manual_backup_request_directory',
            '/var/lib/tradex-backup/manual-requests'
        );

        if (! is_dir($directory) || ! is_writable($directory)) {
            throw new RuntimeException('The protected backup request channel is unavailable.');
        }

        $requestId = (string) Str::uuid();
        $path = $directory.DIRECTORY_SEPARATOR.$requestId.'.json';
        $payload = json_encode([
            'version' => 1,
            'request_id' => $requestId,
            'admin_id' => (int) $admin->getKey(),
            'requested_at' => now()->toIso8601String(),
            'ip_address' => $ipAddress,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        $handle = @fopen($path, 'x');

        if ($handle === false) {
            throw new RuntimeException('The protected backup request could not be created.');
        }

        try {
            if (fwrite($handle, $payload.PHP_EOL) === false || ! fflush($handle)) {
                throw new RuntimeException('The protected backup request could not be written.');
            }
        } catch (\Throwable $exception) {
            @unlink($path);
            throw $exception;
        } finally {
            fclose($handle);
        }

        @chmod($path, 0640);

        return $requestId;
    }
}
