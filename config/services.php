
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
    ],

];
