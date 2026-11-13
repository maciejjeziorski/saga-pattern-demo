<?php

namespace App\Messaging;

use App\Telemetry\Telemetry;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use JsonException;

/** The JSON schema shared by every event: metadata plus an event-specific `data` object. */
final readonly class EventEnvelope
{
    public const VERSION = 1;

    /** @param array<string, mixed> $data */
    public function __construct(
        public string $eventId,
        public string $eventType,
        public string $orderId,
        public string $timestamp,
        public string $producer,
        public array $data,
        // W3C trace context of whatever caused the event, so one trace follows an order.
        public ?string $traceparent = null,
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function create(string $eventType, string $orderId, string $producer, array $data = []): self
    {
        return new self(self::uuid(), $eventType, $orderId, self::now(), $producer, $data, Telemetry::traceparent());
    }

    public function withTraceparent(?string $traceparent): self
    {
        return new self(
            $this->eventId,
            $this->eventType,
            $this->orderId,
            $this->timestamp,
            $this->producer,
            $this->data,
            $traceparent,
        );
    }

    /** UTC with microseconds and a fixed width, so timestamps also sort as strings. */
    public static function now(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z');
    }

    public function toJson(): string
    {
        $traceparent = $this->traceparent === null ? [] : ['traceparent' => $this->traceparent];

        return json_encode(
            [
                'event_id' => $this->eventId,
                'event_type' => $this->eventType,
                'version' => self::VERSION,
                'order_id' => $this->orderId,
                'timestamp' => $this->timestamp,
                'producer' => $this->producer,
                'data' => (object) $this->data,
            ] + $traceparent,
            JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES,
        );
    }

    /** @throws InvalidArgumentException when the message does not follow the schema */
    public static function fromJson(string $json): self
    {
        try {
            $payload = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('Message is not valid JSON.', 0, $e);
        }

        foreach (['event_id', 'event_type', 'order_id', 'timestamp', 'producer'] as $field) {
            if (! is_string($payload[$field] ?? null) || $payload[$field] === '') {
                throw new InvalidArgumentException("Message is missing the \"{$field}\" field.");
            }
        }

        if (($payload['version'] ?? null) !== self::VERSION || ! is_array($payload['data'] ?? null)) {
            throw new InvalidArgumentException('Unsupported version or missing "data" object.');
        }

        return new self(
            $payload['event_id'],
            $payload['event_type'],
            $payload['order_id'],
            $payload['timestamp'],
            $payload['producer'],
            $payload['data'],
            is_string($payload['traceparent'] ?? null) ? $payload['traceparent'] : null,
        );
    }

    /** @return array<string, string> Context for log lines. */
    public function logContext(): array
    {
        return ['event' => $this->eventType, 'order_id' => $this->orderId, 'event_id' => $this->eventId];
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
