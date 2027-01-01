<?php

return [

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI'),
    ],

    'bakong' => [
        'driver' => env('BAKONG_DRIVER', 'mock'),
        'base_url' => env('BAKONG_BASE_URL', 'https://sit-api-bakong.nbc.gov.kh'),
        'token' => env('BAKONG_TOKEN'),

        // Real payments stay off until the live integration has been verified.
        'production_enabled' => (bool) env('BAKONG_PRODUCTION_ENABLED', false),

        // A QR payment without a clear answer from the bank moves to the
        // review list after this many minutes past its expiry time.
        'review_after_minutes' => (int) env('BAKONG_REVIEW_AFTER_MINUTES', 30),
    ],

];
