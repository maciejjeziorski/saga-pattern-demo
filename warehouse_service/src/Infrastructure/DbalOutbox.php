<?php

namespace App\Infrastructure;

use App\Messaging\EventEnvelope;
use App\Messaging\Outbox;
use Doctrine\DBAL\Connection;

final class DbalOutbox implements Outbox
{
    public function __construct(private readonly Connection $db)
    {
    }

    public function add(EventEnvelope $event): void
    {
        $this->db->insert('outbox_messages', ['event_id' => $event->eventId, 'payload' => $event->toJson()]);
    }

    public function pending(int $limit): array
    {
        $rows = $this->db->fetchAllKeyValue(
            'SELECT id, payload FROM outbox_messages WHERE published_at IS NULL ORDER BY id LIMIT ' . $limit,
        );

        return array_map(EventEnvelope::fromJson(...), $rows);
    }

    public function markPublished(int $id): void
    {
        $this->db->executeStatement('UPDATE outbox_messages SET published_at = CURRENT_TIMESTAMP WHERE id = ?', [$id]);
    }
}
