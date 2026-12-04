<?php

return [
    'manual_backup_request_directory' => env(
        'TRADEX_MANUAL_BACKUP_REQUEST_DIRECTORY',
        '/var/lib/tradex-backup/manual-requests'
    ),
];
