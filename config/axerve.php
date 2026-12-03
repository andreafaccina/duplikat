<?php

return [
    'mode' => env('AXERVE_MODE', 'sandbox'),
    'shop_login' => env('AXERVE_SHOP_LOGIN', ''),
    'api_key' => env('AXERVE_API_KEY', ''),
    'recurring_enabled' => (bool) env('AXERVE_RECURRING_ENABLED', false),
];
