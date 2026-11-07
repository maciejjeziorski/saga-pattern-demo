<?php

namespace App\Console\Commands;

use App\Messaging\Outbox;
use App\Messaging\Worker;
use App\Services\SagaEventHandler;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class ConsumeEvents extends Command
{
    protected $signature = 'saga:consume';

    protected $description = 'Publish outbox events and consume this service\'s RabbitMQ queue';

    public function handle(Outbox $outbox, SagaEventHandler $handler): void
    {
        (new Worker(
            config('saga.service'),
            config('saga.rabbitmq_url'),
            $outbox,
            $handler,
            Log::channel(),
            fn () => DB::disconnect(),
            fn () => $handler->expireOverdue(),
        ))->run();
    }
}
