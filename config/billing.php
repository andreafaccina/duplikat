<?php

use App\Services\SecretFiles;

return [
    'stripe' => [
        'secret' => SecretFiles::value(env('STRIPE_SECRET', ''), env('STRIPE_SECRET_FILE'), 'STRIPE_SECRET', allowEmpty: true),
        'webhook_secret' => SecretFiles::value(env('STRIPE_WEBHOOK_SECRET', ''), env('STRIPE_WEBHOOK_SECRET_FILE'), 'STRIPE_WEBHOOK_SECRET', allowEmpty: true),
        'mode' => env('STRIPE_MODE', 'test'),
        'portal_configuration_id' => env('STRIPE_PORTAL_CONFIGURATION_ID', ''),
        'api_version' => '2026-11-18.endive',
    ],
];
