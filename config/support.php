<?php

return [
    'incident_reporting' => env('SUPPORT_INCIDENT_REPORTING', true),
    'email' => 'support@manifestghana.com',
    'from_address' => env('SUPPORT_MAIL_FROM_ADDRESS', env('MAIL_FROM_ADDRESS')),
    'cooldown_seconds' => 900,
];
