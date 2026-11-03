<?php

use App\Infrastructure\OtelLogChannel;
use Monolog\Handler\StreamHandler;
use Monolog\Processor\PsrLogMessageProcessor;

// Only the channels this service uses; Laravel merges in its defaults for the rest.
return [
    'default' => env('LOG_CHANNEL', 'stack'),

    'channels' => [
        'stack' => [
            'driver' => 'stack',
            'channels' => explode(',', (string) env('LOG_STACK', 'stderr')),
            'ignore_exceptions' => false,
        ],

        // `docker compose logs`
        'stderr' => [
            'driver' => 'monolog',
            'level' => env('LOG_LEVEL', 'debug'),
            'handler' => StreamHandler::class,
            'handler_with' => ['stream' => 'php://stderr'],
            'processors' => [PsrLogMessageProcessor::class],
        ],

        // Grafana, through the OpenTelemetry Collector
        'otel' => [
            'driver' => 'custom',
            'via' => OtelLogChannel::class,
        ],
    ],
];
