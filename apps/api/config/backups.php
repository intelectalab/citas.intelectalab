<?php

return [
    'memory_limit' => env('BACKUPS_MEMORY_LIMIT', '1G'),
    'disk_warn_gb' => (float) env('BACKUPS_DISK_WARN_GB', 20),
    'offsite'      => [
        'bucket'     => env('BACKUPS_S3_BUCKET'),
        'region'     => env('BACKUPS_S3_REGION'),
        'endpoint'   => env('BACKUPS_S3_ENDPOINT'),
        'path_style' => env('BACKUPS_S3_PATH_STYLE'),
        'key'        => env('BACKUPS_S3_KEY'),
        'secret'     => env('BACKUPS_S3_SECRET'),
    ],
];
