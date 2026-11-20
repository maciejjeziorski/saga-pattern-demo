<?php

namespace Tests;

use Laravel\Reverb\Contracts\Connection;

/** A WebSocket connection that only keeps what was sent to it. */
final class RecordingConnection extends Connection
{
    /** @var list<string> */
    public array $sent = [];

    /** The parent needs a socket and an application, which nothing under test uses. */
    public function __construct()
    {
    }

    public function identifier(): string
    {
        return 'test';
    }

    public function id(): string
    {
        return 'test';
    }

    public function send(string $message): void
    {
        $this->sent[] = $message;
    }

    public function control(string $type = ''): void
    {
    }

    public function terminate(): void
    {
    }
}
