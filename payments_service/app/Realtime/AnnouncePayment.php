<?php

namespace App\Realtime;

use App\Models\Payment;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Sends a new or changed payment to the browsers, through the WebSocket server. */
final class AnnouncePayment
{
    /** Sent once the surrounding transaction commits; never sent if it rolls back. */
    public static function send(Payment $payment): void
    {
        DB::afterCommit(function () use ($payment): void {
            try {
                Broadcast::on(OpenPayments::CHANNEL)->as('changed')->with([
                    'record' => OpenPayments::row($payment),
                    'total' => OpenPayments::query()->count(),
                ])->sendNow();
            } catch (Throwable $e) {
                // Only the live preview suffers: the saga must go on without the WebSocket server.
                $context = ['payment_id' => $payment->id, 'error' => $e->getMessage()];
                Log::warning('Could not announce a change', $context);
            }
        });
    }
}
