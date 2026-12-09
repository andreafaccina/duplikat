<?php

use App\Services\SecretFiles;

return [
    'token' => SecretFiles::value(env('OPERATIONS_TOKEN', ''), env('OPERATIONS_TOKEN_FILE'), 'OPERATIONS_TOKEN', allowEmpty: true),
    'trusted_proxies' => array_values(array_filter(array_map('trim', explode(',', (string) env('APP_TRUSTED_PROXIES', ''))))),
    'enforce_runtime_role' => (bool) env('OPERATIONS_ENFORCE_RUNTIME_ROLE', true),
    'instance_id' => env('RUNTIME_INSTANCE_ID'),
];
