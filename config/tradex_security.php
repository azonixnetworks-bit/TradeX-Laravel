<?php

return [
    'geoip' => [
        'database' => env('TRADEX_GEOIP_DATABASE', '/var/lib/GeoIP/GeoLite2-Country.mmdb'),
    ],

    'abuse_detection' => [
        'threshold' => (int) env('TRADEX_ABUSE_THRESHOLD', 5),
        'window_minutes' => (int) env('TRADEX_ABUSE_WINDOW_MINUTES', 10),
    ],

    'manual_backup_request_directory' => env(
        'TRADEX_MANUAL_BACKUP_REQUEST_DIRECTORY',
        '/var/lib/tradex-backup/manual-requests'
    ),
];
