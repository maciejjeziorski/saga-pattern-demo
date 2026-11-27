<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Infrastructure\ProcessedEvents;
use App\Messaging\EventEnvelope;
use App\Messaging\EventHandler;
use App\Messaging\EventType;
use App\Messaging\Outbox;
use App\Models\Order;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/** The order state machine: decides the outcome of the saga from the other services' events. */
final class SagaEventHandler implements EventHandler
{
    public function __construct(
        private readonly Outbox $outbox,
        private readonly ProcessedEvents $processed,
    ) {
    }

    public function handle(EventEnvelope $event): void
    {
        DB::transaction(function () use ($event): void {
            if (! $this->processed->claim($event->eventId)) {
                Log::info('Duplicate event ignored', $event->logContext());

                return;
            }

            // The row lock serialises concurrent events for one order.
            $order = Order::lockForUpdate()->find($event->orderId)
                ?? throw new RuntimeException("Unknown order {$event->orderId}.");

            match ($event->eventType) {
                EventType::PRODUCTS_RESERVATION_CONFIRMED => $this->reservationConfirmed($order, $event),
                EventType::PAYMENT_CREATED => $this->paymentCreated($order, $event),
                EventType::PRODUCTS_RESERVATION_FAILED,
                EventType::PAYMENT_FAILED => $this->fail($order, $event),
                EventType::PAYMENT_ACCEPTED => $this->paymentAccepted($order, $event),
                EventType::PAYMENT_REJECTED => $this->paymentRejected($order, $event),
                EventType::PRODUCTS_RESERVATION_UNAVAILABLE => $this->productsUnavailable($order, $event),
                EventType::PRODUCTS_RESERVATION_SHIPPED => $this->productsShipped($order, $event),
                // Confirmations of compensation and refunds need no state change.
                default => Log::info("Noted {$event->eventType}", $event->logContext()),
            };
        });
    }

    /**
     * Cancels the orders that waited too long: still CREATED after the creation timeout, or
     * still PENDING after the payment timeout. Called regularly by the worker.
     */
    public function expireOverdue(): void
    {
        $limits = [
            [OrderStatus::Created, 'created_at', (int) config('saga.creation_timeout'),
                'Timeout: the stock and the payment were not confirmed in time'],
            [OrderStatus::Pending, 'pending_at', (int) config('saga.payment_timeout'),
                'Timeout: the payment was not made in time'],
        ];

        foreach ($limits as [$status, $column, $seconds, $reason]) {
            $ids = Order::where('status', $status)
                ->where($column, '<=', now()->subSeconds($seconds))
                // Shipped products were paid for: only the news of the payment is still on its way.
                ->whereNull('shipped_at')
                ->limit(100)
                ->pluck('id');

            foreach ($ids as $id) {
                DB::transaction(function () use ($id, $status, $reason): void {
                    // The order may have moved on since it was selected.
                    $order = Order::lockForUpdate()->find($id);

                    if ($order !== null && $order->status === $status && $order->shipped_at === null) {
                        $this->markFailed($order, $reason);
                    }
                });
            }
        }
    }

    public function giveUp(EventEnvelope $event, Throwable $reason): void
    {
        Log::critical('Order event needs manual attention (see the dead-letter queue)', $event->logContext());
    }

    private function reservationConfirmed(Order $order, EventEnvelope $event): void
    {
        if ($order->status !== OrderStatus::Created) {
            $this->ignore($order, $event);

            return;
        }

        $order->reservation_confirmed_at = now();
        $this->moveToPendingIfReady($order);
    }

    private function paymentCreated(Order $order, EventEnvelope $event): void
    {
        if ($order->status !== OrderStatus::Created) {
            $this->ignore($order, $event);

            return;
        }

        $order->payment_id = $event->data['payment_id'];
        $order->payment_url = $event->data['payment_url'];
        $this->moveToPendingIfReady($order);
    }

    private function moveToPendingIfReady(Order $order): void
    {
        if ($order->reservation_confirmed_at === null || $order->payment_id === null) {
            $order->save();
            Log::info('Waiting for the other confirmation', [
                'order_id' => $order->id,
                'reservation_confirmed' => $order->reservation_confirmed_at !== null,
                'payment_created' => $order->payment_id !== null,
            ]);

            return;
        }

        $order->status = OrderStatus::Pending;
        $order->pending_at = now();
        $order->save();

        $this->emit(EventType::ORDER_PENDING, $order, ['payment_id' => $order->payment_id]);
        Log::info('Order is now PENDING', ['order_id' => $order->id]);
    }

    private function fail(Order $order, EventEnvelope $event): void
    {
        // A second failure for the same order must not emit OrderFailed again.
        if ($order->status !== OrderStatus::Created) {
            $this->ignore($order, $event);

            return;
        }

        $this->markFailed($order, $event->eventType . ': ' . ($event->data['reason'] ?? 'unknown'));
    }

    /** The goods are gone after the order was paid, or is about to be: cancel it, which also refunds the payment. */
    private function productsUnavailable(Order $order, EventEnvelope $event): void
    {
        if ($order->status === OrderStatus::Failed) {
            $this->ignore($order, $event);

            return;
        }

        $this->markFailed($order, $event->eventType . ': ' . ($event->data['reason'] ?? 'unknown'));
    }

    /** The one place where an order fails: OrderFailed makes the other services compensate. */
    private function markFailed(Order $order, string $reason): void
    {
        $order->pending_at = null;
        $order->status = OrderStatus::Failed;
        $order->failure_reason = mb_substr($reason, 0, 255);
        $order->save();

        $this->emit(EventType::ORDER_FAILED, $order, ['reason' => $order->failure_reason]);
        Log::warning('Order FAILED', ['order_id' => $order->id, 'reason' => $order->failure_reason]);
    }

    private function paymentAccepted(Order $order, EventEnvelope $event): void
    {
        $this->recordAttempt($order, $event, true);

        if ($order->status === OrderStatus::Failed) {
            // The order failed first, so OrderFailed makes the payments service refund this payment.
            Log::warning('Payment accepted for a FAILED order: it will be refunded', $event->logContext());
            $order->save();

            return;
        }

        $newlyPaid = $order->status !== OrderStatus::Paid;
        $order->status = OrderStatus::Paid;
        $order->save();
        Log::info('Order is now PAID', ['order_id' => $order->id]);

        // The news of the shipment can arrive before that of the payment.
        if ($newlyPaid && $order->shipped_at !== null) {
            $this->complete($order);
        }
    }

    private function productsShipped(Order $order, EventEnvelope $event): void
    {
        if ($order->status === OrderStatus::Failed || $order->shipped_at !== null) {
            $this->ignore($order, $event);

            return;
        }

        $order->shipped_at = now();
        $order->save();

        if ($order->status === OrderStatus::Paid) {
            $this->complete($order);
        }
    }

    /** The one place where an order is completed: paid and shipped, nothing can undo it. */
    private function complete(Order $order): void
    {
        $this->emit(EventType::ORDER_COMPLETED, $order, []);
        Log::info('Order is completed', ['order_id' => $order->id]);
    }

    private function paymentRejected(Order $order, EventEnvelope $event): void
    {
        // The status stays as it is, so the customer can try again.
        $this->recordAttempt($order, $event, false);
        $order->save();
        Log::warning('Payment attempt rejected', ['order_id' => $order->id, 'status' => $order->status->value]);
    }

    private function recordAttempt(Order $order, EventEnvelope $event, bool $success): void
    {
        // A late, older event must not overwrite a newer attempt.
        if ($order->last_payment_at !== null && strcmp($event->timestamp, $order->last_payment_at) < 0) {
            return;
        }

        $order->last_payment_success = $success;
        $order->last_payment_method = $event->data['payment_method'];
        $order->last_payment_at = $event->timestamp;
        $order->last_payment_failure_reason = $event->data['failure_reason'] ?? null;
    }

    /** @param array<string, mixed> $data */
    private function emit(string $type, Order $order, array $data): void
    {
        $this->outbox->add(EventEnvelope::create($type, $order->id, config('saga.service'), $data));
    }

    private function ignore(Order $order, EventEnvelope $event): void
    {
        Log::info("Ignoring {$event->eventType} for an order in status {$order->status->value}", $event->logContext());
    }
}
