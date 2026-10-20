<?php

return [
    'platform' => [
        'admin_ids' => array_values(array_filter(array_map('trim', explode(',', (string) env('TSL_PLATFORM_ADMIN_IDS', ''))))),
        'admin_emails' => array_values(array_filter(array_map('trim', explode(',', (string) env('TSL_PLATFORM_ADMIN_EMAILS', ''))))),
    ],
    'ntk_ai' => [
        'mode' => env('AI_MODE', 'off'),
        'url' => env('NTK_AI_ENGINE_URL'),
        'token' => env('NTK_AI_ENGINE_TOKEN'),
        'timeout' => min(30, max(1, (int) env('NTK_AI_ENGINE_TIMEOUT', 15))),
        'free_first' => true,
        'allow_paid_fallback' => (bool) env('NTK_AI_ALLOW_PAID_FALLBACK', false),
    ],
];
