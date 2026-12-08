<?php

return [
    'memory_limit' => env('BACKUPS_MEMORY_LIMIT', '1G'),
    'disk_warn_gb' => (float) env('BACKUPS_DISK_WARN_GB', 20),
];
