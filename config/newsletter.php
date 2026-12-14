<?php

return [
    'acquisition_enabled' => (bool) env('NEWSLETTER_ACQUISITION_ENABLED', false),
    'live_enabled' => (bool) env('NEWSLETTER_LIVE_ENABLED', false),
    'notice_version' => env('NEWSLETTER_NOTICE_VERSION'),
    'privacy_url' => env('NEWSLETTER_PRIVACY_URL'),
    'fingerprint_key' => env('NEWSLETTER_FINGERPRINT_KEY'),
    'sender_details' => env('NEWSLETTER_SENDER_DETAILS'),
    'sandbox_recipient' => env('NEWSLETTER_SANDBOX_RECIPIENT'),
    'sends_per_second' => (int) env('NEWSLETTER_SENDS_PER_SECOND', 1),
    'retention_enabled' => (bool) env('NEWSLETTER_RETENTION_ENABLED', false),
    'pending_retention_days' => (int) env('NEWSLETTER_PENDING_RETENTION_DAYS', 14),
    'delivery_retention_days' => (int) env('NEWSLETTER_DELIVERY_RETENTION_DAYS', 365),
    'confirmation_minutes' => 60,
];
