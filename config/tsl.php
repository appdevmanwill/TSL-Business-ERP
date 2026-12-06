<?php

return [
    'default_currency' => 'NGN',
    // Offline fixture tooling uses this flag; it does not limit application access.
    'demo_enabled' => (bool) env('TSL_DEMO_ENABLED', false),
    'registration_enabled' => env('TSL_REGISTRATION_ENABLED', true),
    'webhook_hosts' => preg_split('/\s*,\s*/', trim((string) env('TSL_WEBHOOK_HOSTS', '')), -1, PREG_SPLIT_NO_EMPTY),
    'ai_modes' => ['off', 'chat', 'assist', 'agent'],
    'roles' => ['super_admin', 'administrator', 'owner', 'finance_manager', 'accountant', 'bookkeeper', 'auditor', 'sales_officer', 'purchasing_officer', 'cashier', 'project_manager', 'branch_manager', 'standard_user', 'read_only'],
];
