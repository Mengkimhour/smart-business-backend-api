<?php

return [

    // Emails are sent by "php artisan queue:work", never while a person waits for an answer.
    'default' => env('QUEUE_CONNECTION', 'database'),

    'connections' => [
        'sync' => [
            'driver' => 'sync',
        ],

        'database' => [
            'driver' => 'database',
            'table' => 'jobs',
            'queue' => 'default',
            // After this many seconds a job of a dead worker starts again. It must stay longer than the
            // --timeout of the worker (60), or two workers could send the same email. The order is always:
            // MAIL_TIMEOUT (15) < timeout of the worker (60) < retry_after (120).
            'retry_after' => (int) env('QUEUE_RETRY_AFTER', 120),
            'after_commit' => true,
        ],
    ],

    'failed' => [
        'driver' => 'database-uuids',
        'database' => env('DB_CONNECTION', 'pgsql'),
        'table' => 'failed_jobs',
    ],

    // Write a warning when an email is ready for so many seconds and no worker takes it.
    'warn_after' => (int) env('QUEUE_WARN_AFTER', 300),

];
