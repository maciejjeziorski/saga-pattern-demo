<?php

// Overrides only the applications of the package's configuration, to restrict who may connect.
return [
    'apps' => [
        'provider' => 'config',

        'apps' => [
            [
                'key' => env('REVERB_APP_KEY'),
                'secret' => env('REVERB_APP_SECRET'),
                'app_id' => env('REVERB_APP_ID'),
                // Host names of the Web Service; Reverb compares only the host of the Origin header.
                'allowed_origins' => array_map(
                    fn (string $origin) => (string) parse_url($origin, PHP_URL_HOST),
                    explode(',', env('WEB_SERVICE_ORIGINS', 'http://localhost:8000,http://127.0.0.1:8000')),
                ),
                'ping_interval' => 60,
                'activity_timeout' => 30,
                'max_message_size' => 10_000,
                // Browsers only listen.
                'accept_client_events_from' => 'none',
            ],
        ],
    ],
];
