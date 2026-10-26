<?php

namespace App\Messaging;

use Throwable;

interface EventHandler
{
    /**
     * Must be idempotent: the same event can be delivered more than once.
     * Throwing makes the worker retry the event later.
     */
    public function handle(EventEnvelope $event): void;

    /** Called once all retries are used up, before the event is dead-lettered. */
    public function giveUp(EventEnvelope $event, Throwable $reason): void;
}
