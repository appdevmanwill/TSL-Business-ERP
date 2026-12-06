<?php

return [
    // The public_html deployment sets Laravel's public path before bootstrap.
    // Dompdf otherwise falls back to base_path('public'), which is not served
    // or present inside the protected application directory.
    'public_path' => public_path(),
    'options' => [
        'enable_php' => false,
        'enable_javascript' => false,
        'enable_remote' => false,
    ],
];
