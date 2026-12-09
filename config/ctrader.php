<?php

return [
    'client_id' => env('CTRADER_CLIENT_ID', ''),
    'client_secret' => env('CTRADER_CLIENT_SECRET', ''),
    'redirect_uri' => env('CTRADER_REDIRECT_URI', ''),
    'request_timeout_seconds' => (int) env('CTRADER_REQUEST_TIMEOUT_SECONDS', 10),
    'request_timeout' => (int) env('CTRADER_REQUEST_TIMEOUT_SECONDS', 10),
    'reconcile_interval_seconds' => (int) env('CTRADER_RECONCILE_INTERVAL_SECONDS', 15),
    'lease_seconds' => (int) env('CTRADER_LEASE_SECONDS', 120),
    'max_event_age_seconds' => (int) env('CTRADER_MAX_EVENT_AGE_SECONDS', 30),
    'symbol_max_age_seconds' => (int) env('CTRADER_SYMBOL_MAX_AGE_SECONDS', 86400),
    'copy_pending_orders' => (bool) env('CTRADER_COPY_PENDING_ORDERS', false),
];
