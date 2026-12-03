<?php

return [
    'stripe' => [
        'secret' => env('STRIPE_SECRET', ''),
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET', ''),
        'mode' => env('STRIPE_MODE', 'test'),
        'portal_configuration_id' => env('STRIPE_PORTAL_CONFIGURATION_ID', ''),
        'api_version' => '2026-11-18.endive',
    ],
];
