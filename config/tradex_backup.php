<?php

return [
    'state_directory' => env('TRADEX_BACKUP_STATE_DIRECTORY', '/var/lib/tradex-backup'),
    'schedule' => 'Daily at 02:30 Asia/Colombo',
    'local_retention_days' => 14,
    'google_destination' => 'TradeX VPS Backups/daily',
];
