<?php

return [
    'enabled' => filter_var(env('DEMO_MODE', false), FILTER_VALIDATE_BOOL),
    'max_accounts' => max(1, (int) env('DEMO_MAX_ACCOUNTS', 100)),
    'owner_email' => strtolower(trim((string) env('DEMO_OWNER_EMAIL', ''))),
    'account_email_domain' => 'demo.invalid',
    'account_creation_lock' => 'room-booking:demo-account-provision',
];
