<?php

namespace App\Listeners;

use App\Realtime\OpenOrders;
use Illuminate\Support\Facades\Log;
use Laravel\Reverb\Events\MessageReceived;
use Throwable;

/**
 * Runs in the WebSocket server: answers a subscription with all open orders, to that browser only.
 * A browser subscribes again when it needs the list anew.
 */
final class SendOpenOrders
{
    public function handle(MessageReceived $received): void
    {
        $message = json_decode($received->message, true);
        $data = $message['data'] ?? null;
        $data = is_string($data) ? json_decode($data, true) : $data;

        $subscribes = ($message['event'] ?? null) === 'pusher:subscribe';

        if (! $subscribes || ($data['channel'] ?? null) !== OpenOrders::CHANNEL) {
            return;
        }

        try {
            [$event, $payload] = ['snapshot', OpenOrders::snapshot()];
        } catch (Throwable $e) {
            Log::error('Could not read the open orders', ['error' => $e->getMessage()]);
            [$event, $payload] = ['snapshot-failed', []];
        }

        $received->connection->send((string) json_encode([
            'event' => $event,
            'channel' => OpenOrders::CHANNEL,
            'data' => json_encode($payload),
        ]));
    }
}
