<?php

use App\Services\SecretFiles;

return [
    'mode' => env('AXERVE_MODE', 'sandbox'),
    'shop_login' => env('AXERVE_SHOP_LOGIN', ''),
    'api_key' => SecretFiles::value(env('AXERVE_API_KEY', ''), env('AXERVE_API_KEY_FILE'), 'AXERVE_API_KEY', allowEmpty: true),
    'recurring_enabled' => (bool) env('AXERVE_RECURRING_ENABLED', false),
];
