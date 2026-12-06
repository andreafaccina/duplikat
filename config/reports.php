<?php

return [
    'export_disk' => env('REPORT_EXPORT_DISK', 'report_exports'),
    'max_rows' => 100000,
    'max_bytes' => 67108864,
    'ttl_hours' => 24,
    'active_per_user' => 2,
    'chunk_size' => 500,
];
