<?php

namespace App\Infrastructure;

use Doctrine\DBAL\Connection;

/** Inbox used to make event handling idempotent. */
final class ProcessedEvents
{
    public function __construct(private readonly Connection $db)
    {
    }

    /** Call inside the handler's transaction. Returns false when the event was already processed. */
    public function claim(string $eventId): bool
    {
        return $this->db->executeStatement(
            'INSERT INTO processed_events (event_id) VALUES (?) ON CONFLICT DO NOTHING',
            [$eventId],
        ) === 1;
    }
}
