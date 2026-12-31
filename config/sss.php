<?php

return [
    'email' => [
        'product_name' => 'Smart School Suite',
        'logo_url'     => env('SSS_EMAIL_LOGO_URL', 'https://assets.smartschoolsuite.com/branding/sss-logo.png'),
        'logo_width'   => 100,
        'support_email' => env('SSS_SUPPORT_EMAIL'),
    ],

    // Whether teachers can only enter marks once the exam has started. Off
    // while the feature is being tested; turn it on before schools rely on it.
    'marks_wait_for_exam_start' => (bool) env('SSS_MARKS_WAIT_FOR_EXAM_START', false),
];
