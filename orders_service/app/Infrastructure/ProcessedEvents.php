<?php

namespace App\Infrastructure;

use Illuminate\Support\Facades\DB;

/** Inbox used to make event handling idempotent. */
final class ProcessedEvents
{
    /**
     * Records the event. Call inside the handler's transaction, so the record is
     * rolled back together with the changes if handling fails.
     *
     * @return bool false when the event was already processed
     */
    public function claim(string $eventId): bool
    {
        return DB::table('processed_events')->insertOrIgnore([
            'event_id' => $eventId,
            'processed_at' => now(),
        ]) === 1;
    }
}
