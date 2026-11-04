<?php

namespace App\Messaging;

use InvalidArgumentException;
use PhpAmqpLib\Connection\AMQPStreamConnection;

final class RabbitMq
{
    private const HEARTBEAT_SECONDS = 30;

    /** @param string $url amqp://user:password@host:port/vhost (URL-encoded) */
    public static function connect(string $url): AMQPStreamConnection
    {
        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['host'])) {
            throw new InvalidArgumentException('RABBITMQ_URL is not a valid AMQP URL.');
        }

        $vhost = rawurldecode(substr($parts['path'] ?? '', 1));

        return new AMQPStreamConnection(
            host: $parts['host'],
            port: $parts['port'] ?? 5672,
            user: rawurldecode($parts['user'] ?? 'guest'),
            password: rawurldecode($parts['pass'] ?? 'guest'),
            vhost: $vhost === '' ? '/' : $vhost,
            connection_timeout: 5.0,
            read_write_timeout: self::HEARTBEAT_SECONDS * 2.0,
            keepalive: true,
            heartbeat: self::HEARTBEAT_SECONDS,
        );
    }
}
