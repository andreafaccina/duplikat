<?php

use App\Services\SecretFiles;

return [
    'netting_enabled' => (bool) env('TERMINAL_NETTING_ENABLED', false),
    'gateway_wake_url' => env('TERMINAL_GATEWAY_WAKE_URL', ''),
    'gateway_wake_token' => SecretFiles::value(env('TERMINAL_GATEWAY_WAKE_TOKEN', ''), env('TERMINAL_GATEWAY_WAKE_TOKEN_FILE'), 'TERMINAL_GATEWAY_WAKE_TOKEN', allowEmpty: true),
];
