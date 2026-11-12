<?php

namespace App\Messaging;

use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;
use RuntimeException;

/** Publishes persistent messages and returns only after the broker has confirmed them. */
final class Publisher
{
    private const CONFIRM_TIMEOUT_SECONDS = 5;

    private ?string $failure = null;

    public function __construct(private readonly AMQPChannel $channel)
    {
        $channel->confirm_select();
        $channel->set_nack_handler(function (): void {
            $this->failure = 'The broker rejected the message.';
        });
        $channel->set_return_listener(function (int $code, string $text): void {
            $this->failure = "The message could not be routed: {$code} {$text}";
        });
    }

    public function publish(EventEnvelope $event): void
    {
        $this->send($event->toJson(), Topology::EXCHANGE, $event->eventType, [
            'message_id' => $event->eventId,
            'type' => $event->eventType,
        ]);
    }

    /** @param array<string, mixed> $properties */
    public function send(
        string $body,
        string $exchange,
        string $routingKey,
        array $properties = [],
        int $attempts = 0,
    ): void {
        $message = new AMQPMessage($body, $properties + [
            'content_type' => 'application/json',
            'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
            'application_headers' => new AMQPTable(['x-attempts' => $attempts]),
        ]);

        $this->failure = null;
        $this->channel->basic_publish($message, $exchange, $routingKey, mandatory: true);
        $this->channel->wait_for_pending_acks_returns(self::CONFIRM_TIMEOUT_SECONDS);

        $failure = $this->failure();

        if ($failure !== null) {
            throw new RuntimeException($failure);
        }
    }

    /** Set by the channel's callbacks while it waits for the confirmation. */
    private function failure(): ?string
    {
        return $this->failure;
    }
}
