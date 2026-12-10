<?php

return [
    'terminal_timezones' => json_decode((string) env('FINANCIAL_TERMINAL_TIMEZONES', '{}'), true) ?: [],
    'history_days' => max(1, min(3650, (int) env('FINANCIAL_HISTORY_DAYS', 366))),
];
