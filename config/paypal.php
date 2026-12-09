<?php

use App\Services\SecretFiles;

return [
    'mode' => env('PAYPAL_MODE', 'sandbox'),
    'client_id' => env('PAYPAL_CLIENT_ID', ''),
    'secret' => SecretFiles::value(env('PAYPAL_SECRET', ''), env('PAYPAL_SECRET_FILE'), 'PAYPAL_SECRET', allowEmpty: true),
    'webhook_id' => env('PAYPAL_WEBHOOK_ID', ''),
];
