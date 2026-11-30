<?php

return [
    // Separate institutional deployments opt in individually. No default connection.
    'enabled' => env('EMAIL_MANAGEMENT_ENABLED', false),
    'url' => env('MAILCOW_URL', ''),
    'api_key' => env('MAILCOW_API_KEY', ''),
    'domains' => array_values(array_filter(array_map('trim', explode(',', env('MAILCOW_MANAGED_DOMAINS', ''))))),
    'default_quota_mb' => 1024,
    'max_quota_mb' => 10240,
];
