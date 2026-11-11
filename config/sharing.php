<?php

return [
    'week_expiry_days' => (int) env('MEAL_PLAN_SHARE_EXPIRY_DAYS', 7),
    'week_retention_days' => (int) env('MEAL_PLAN_SHARE_RETENTION_DAYS', 30),
];
