<?php

return [
    'netting_enabled' => (bool) env('TERMINAL_NETTING_ENABLED', false),
    'gateway_wake_url' => env('TERMINAL_GATEWAY_WAKE_URL', ''),
    'gateway_wake_token' => env('TERMINAL_GATEWAY_WAKE_TOKEN', ''),
];
