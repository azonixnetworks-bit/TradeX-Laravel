<?php

namespace App\Services\Admin\Settings;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;

class BackupStatusService
{
    public function snapshot(): array
    {
        $directory = (string) config('tradex_backup.state_directory');
        $status = $this->readJson($directory.'/status.json');
        $history = collect(File::glob($directory.'/history/*.json'))
            ->sortDesc()
            ->take(30)
            ->map(fn (string $path): array => $this->readJson($path))
            ->filter()
            ->values()
            ->all();

        return [
            'status' => $status,
            'history' => $history,
            'schedule' => (string) config('tradex_backup.schedule'),
            'retentionDays' => (int) config('tradex_backup.local_retention_days'),
            'googleDestination' => (string) config('tradex_backup.google_destination'),
        ];
    }

    public function requestBackup(): bool
    {
        $directory = (string) config('tradex_backup.state_directory');
        File::ensureDirectoryExists($directory, 0770);

        return File::put(
            $directory.'/run-requested',
            Carbon::now()->toIso8601String()."\n",
            true
        ) !== false;
    }

    private function readJson(string $path): array
    {
        if (! File::isReadable($path)) {
            return [];
        }

        $decoded = json_decode((string) File::get($path), true);

        return is_array($decoded) ? $decoded : [];
    }
}
