<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Default Queue Connection Name
    |--------------------------------------------------------------------------
    |
    | Laravel's queue API supports an assortment of back-ends via a single
    | API, giving you convenient access to each back-end using the same
    | syntax for every one. Here you may define a default connection.
    |
    */
    'default' => env('QUEUE_CONNECTION', 'file'),

    'connections' => [
        'null' => [],
        'file' => [
            'driver' => 'file',
        ],

        'sqs' => [
            'driver' => 'sqs',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'prefix' => env('SQS_PREFIX', 'https://sqs.us-east-1.amazonaws.com/your-account-id'),
            'queue' => env('SQS_QUEUE', 'your-queue-name'),
            'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
        ],

        // Symfony Messenger. Leave "dsn" out to use the bus of framework.messenger.
        // 'messenger' => [
        //     'driver' => 'messenger',
        //     'dsn' => env('MESSENGER_TRANSPORT_DSN'),
        //     'retries' => 3,
        // ],
    ]
];
