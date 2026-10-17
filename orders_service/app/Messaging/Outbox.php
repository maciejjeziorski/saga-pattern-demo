<?php

namespace App\Messaging;

/**
 * Transactional outbox: events are stored in the same database transaction as the
 * state change that caused them, and published to RabbitMQ afterwards by the worker.
 */
interface Outbox
{
    public function add(EventEnvelope $event): void;

    /** @return array<int, EventEnvelope> Unpublished events keyed by outbox row ID, oldest first. */
    public function pending(int $limit): array;

    public function markPublished(int $id): void;
}
