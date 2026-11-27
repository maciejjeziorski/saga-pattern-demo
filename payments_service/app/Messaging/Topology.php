<?php

namespace App\Messaging;

use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Wire\AMQPTable;

/**
 * One topic exchange; each service has a main queue, a retry queue and a dead-letter queue.
 *
 * Every service declares the whole topology, so an event published before its consumer
 * has ever started is still kept in that consumer's queue.
 * This file must be identical in all three services.
 */
final class Topology
{
    public const EXCHANGE = 'saga.events';

    public const DEAD_LETTER_EXCHANGE = 'saga.dlx';

    private const RETRY_DELAY_MS = 3000;

    private const BINDINGS = [
        'orders_service' => [
            EventType::PRODUCTS_RESERVATION_CONFIRMED,
            EventType::PRODUCTS_RESERVATION_FAILED,
            EventType::PRODUCTS_RESERVATION_CANCELED,
            EventType::PRODUCTS_RESERVATION_SHIPPED,
            EventType::PRODUCTS_RESERVATION_UNAVAILABLE,
            EventType::PAYMENT_CREATED,
            EventType::PAYMENT_FAILED,
            EventType::PAYMENT_CANCELED,
            EventType::PAYMENT_ACCEPTED,
            EventType::PAYMENT_REJECTED,
            EventType::PAYMENT_REFUNDED,
        ],
        'warehouse_service' => [
            EventType::ORDER_CREATED,
            EventType::ORDER_FAILED,
            EventType::ORDER_COMPLETED,
            EventType::PAYMENT_ACCEPTED,
        ],
        'payments_service' => [
            EventType::ORDER_CREATED,
            EventType::ORDER_PENDING,
            EventType::ORDER_FAILED,
            EventType::ORDER_COMPLETED,
        ],
    ];

    public static function queue(string $service): string
    {
        return "{$service}.events";
    }

    public static function retryQueue(string $service): string
    {
        return self::queue($service) . '.retry';
    }

    public static function declare(AMQPChannel $channel): void
    {
        $channel->exchange_declare(self::EXCHANGE, 'topic', false, true, false);
        $channel->exchange_declare(self::DEAD_LETTER_EXCHANGE, 'direct', false, true, false);

        foreach (self::BINDINGS as $service => $eventTypes) {
            $queue = self::queue($service);

            $channel->queue_declare("{$queue}.dead", false, true, false, false);
            $channel->queue_bind("{$queue}.dead", self::DEAD_LETTER_EXCHANGE, $queue);

            $channel->queue_declare($queue, false, true, false, false, false, new AMQPTable([
                'x-dead-letter-exchange' => self::DEAD_LETTER_EXCHANGE,
                'x-dead-letter-routing-key' => $queue,
            ]));

            // Messages wait here, then return to the main queue through the default exchange.
            $channel->queue_declare(self::retryQueue($service), false, true, false, false, false, new AMQPTable([
                'x-message-ttl' => self::RETRY_DELAY_MS,
                'x-dead-letter-exchange' => '',
                'x-dead-letter-routing-key' => $queue,
            ]));

            foreach ($eventTypes as $eventType) {
                $channel->queue_bind($queue, self::EXCHANGE, $eventType);
            }
        }
    }
}
