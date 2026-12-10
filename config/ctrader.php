<?php

use App\Services\SecretFiles;

return [
    'financial_auto_enabled' => (bool) env('CTRADER_FINANCIAL_AUTO_ENABLED', true),
    'client_id' => env('CTRADER_CLIENT_ID', ''),
    'client_secret' => SecretFiles::value(env('CTRADER_CLIENT_SECRET', ''), env('CTRADER_CLIENT_SECRET_FILE'), 'CTRADER_CLIENT_SECRET', allowEmpty: true),
    'redirect_uri' => env('CTRADER_REDIRECT_URI', ''),
    'request_timeout_seconds' => (int) env('CTRADER_REQUEST_TIMEOUT_SECONDS', 10),
    'request_timeout' => (int) env('CTRADER_REQUEST_TIMEOUT_SECONDS', 10),
    'reconcile_interval_seconds' => (int) env('CTRADER_RECONCILE_INTERVAL_SECONDS', 15),
    'lease_seconds' => (int) env('CTRADER_LEASE_SECONDS', 120),
    'max_event_age_seconds' => (int) env('CTRADER_MAX_EVENT_AGE_SECONDS', 30),
    'symbol_max_age_seconds' => (int) env('CTRADER_SYMBOL_MAX_AGE_SECONDS', 86400),
    'copy_pending_orders' => (bool) env('CTRADER_COPY_PENDING_ORDERS', false),
    'supervisor' => [
        'concurrency' => (int) env('CTRADER_SUPERVISOR_CONCURRENCY', 8),
        'shard_count' => (int) env('CTRADER_SUPERVISOR_SHARD_COUNT', 1),
        'shard_index' => (int) env('CTRADER_SUPERVISOR_SHARD_INDEX', 0),
        'poll_seconds' => (float) env('CTRADER_SUPERVISOR_POLL_SECONDS', 1),
        'discovery_limit' => (int) env('CTRADER_SUPERVISOR_DISCOVERY_LIMIT', 100),
        'restart_backoff_seconds' => (float) env('CTRADER_SUPERVISOR_RESTART_BACKOFF_SECONDS', 2),
        'restart_max_backoff_seconds' => (float) env('CTRADER_SUPERVISOR_RESTART_MAX_BACKOFF_SECONDS', 60),
        'stop_grace_seconds' => (float) env('CTRADER_SUPERVISOR_STOP_GRACE_SECONDS', 20),
        'stable_seconds' => (float) env('CTRADER_SUPERVISOR_STABLE_SECONDS', 60),
    ],
];
