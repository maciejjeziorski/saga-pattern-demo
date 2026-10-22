<?php

namespace App\Infrastructure;

use App\Messaging\EventEnvelope;
use App\Messaging\Outbox;
use Illuminate\Support\Facades\DB;

final class DatabaseOutbox implements Outbox
{
    public function add(EventEnvelope $event): void
    {
        DB::table('outbox_messages')->insert([
            'event_id' => $event->eventId,
            'payload' => $event->toJson(),
            'created_at' => now(),
        ]);
    }

    public function pending(int $limit): array
    {
        return DB::table('outbox_messages')
            ->whereNull('published_at')
            ->orderBy('id')
            ->limit($limit)
            ->pluck('payload', 'id')
            ->map(fn (string $payload) => EventEnvelope::fromJson($payload))
            ->all();
    }

    public function markPublished(int $id): void
    {
        DB::table('outbox_messages')->where('id', $id)->update(['published_at' => now()]);
    }
}
