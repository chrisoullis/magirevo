<?php

return [
    'enabled' => (bool) env('ANALYTICS_ENABLED', false),
    'share_enabled' => (bool) env('ANALYTICS_SHARE_ENABLED', false),
    'product_enabled' => (bool) env('ANALYTICS_PRODUCT_ENABLED', false),
    'public_share_count_enabled' => (bool) env('ANALYTICS_PUBLIC_SHARE_COUNT_ENABLED', false),
    'public_share_count_threshold' => 20,
    'suppression_threshold' => 20,
    'raw_retention_days' => 90,
    'aggregate_retention_months' => 13,
    'retention_enabled' => (bool) env('ANALYTICS_RETENTION_ENABLED', false),
    'reporting_timezone' => 'UTC',
];
