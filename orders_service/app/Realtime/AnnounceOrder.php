<?php

namespace App\Realtime;

use App\Models\Order;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Sends a new or changed order to the browsers, through the WebSocket server. */
final class AnnounceOrder
{
    /** Sent once the surrounding transaction commits; never sent if it rolls back. */
    public static function send(Order $order): void
    {
        DB::afterCommit(function () use ($order): void {
            try {
                Broadcast::on(OpenOrders::CHANNEL)->as('changed')->with([
                    'record' => OpenOrders::row($order),
                    'total' => OpenOrders::query()->count(),
                ])->sendNow();
            } catch (Throwable $e) {
                // Only the live preview suffers: the saga must go on without the WebSocket server.
                $context = ['order_id' => $order->id, 'error' => $e->getMessage()];
                Log::warning('Could not announce a change', $context);
            }
        });
    }
}
