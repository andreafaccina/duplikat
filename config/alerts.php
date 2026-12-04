<?php

return [
    'enabled' => (bool) env('OPERATIONAL_ALERTS_ENABLED', true),
    'email_enabled' => (bool) env('OPERATIONAL_ALERT_EMAIL_ENABLED', false),
    'grace_seconds' => (int) env('OPERATIONAL_ALERT_GRACE_SECONDS', 120),
];
