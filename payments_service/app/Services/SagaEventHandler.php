<?php

namespace App\Services;

use App\Enums\PaymentStatus;
use App\Infrastructure\ProcessedEvents;
use App\Messaging\EventEnvelope;
use App\Messaging\EventHandler;
use App\Messaging\EventType;
use App\Messaging\Outbox;
use App\Models\Payment;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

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

            match ($event->eventType) {
                EventType::ORDER_CREATED => $this->createPayment($event),
                EventType::ORDER_PENDING => $this->openPayment($event),
                EventType::ORDER_FAILED => $this->cancelPayment($event),
                // The money has been taken already: nothing more to do.
                EventType::ORDER_COMPLETED => Log::info('Noted OrderCompleted', $event->logContext()),
                default => Log::warning('Unexpected event', $event->logContext()),
            };
        });
    }

    public function giveUp(EventEnvelope $event, Throwable $reason): void
    {
        Log::critical('Payment event could not be processed', $event->logContext());

        if ($event->eventType !== EventType::ORDER_CREATED) {
            return;
        }

        // Tell the orders service, so the order does not stay in CREATED.
        DB::transaction(function () use ($event): void {
            if ($this->find($event->orderId) === null) {
                $this->recordFailure($event, 'The payment could not be created.');
            }
        });
    }

    private function createPayment(EventEnvelope $event): void
    {
        // Also covers an OrderFailed that overtook this event.
        if ($this->find($event->orderId) !== null) {
            Log::info('A payment record already exists', $event->logContext());

            return;
        }

        $total = $event->data['total_price'] ?? throw new InvalidArgumentException('total_price is missing.');
        $cents = Money::toCents($total);

        if ($cents <= 0 || $cents > Money::toCents(config('saga.max_amount'))) {
            $this->recordFailure($event, 'The amount is outside the accepted range.');

            return;
        }

        $payment = Payment::create([
            'order_id' => $event->orderId,
            'amount_cents' => $cents,
            'status' => PaymentStatus::Created,
        ]);

        $this->emit(EventType::PAYMENT_CREATED, $event->orderId, [
            'payment_id' => $payment->id,
            'amount' => Money::fromCents($cents),
            'payment_url' => rtrim(config('saga.public_url'), '/') . "/payments/{$payment->id}/pay",
        ]);
        Log::info('Payment created', ['order_id' => $event->orderId, 'payment_id' => $payment->id]);
    }

    private function openPayment(EventEnvelope $event): void
    {
        $payment = $this->find($event->orderId)
            ?? throw new RuntimeException('No payment exists for this order yet.');

        if ($payment->status === PaymentStatus::Created) {
            $payment->update(['status' => PaymentStatus::Pending]);
            Log::info('Payment is now payable', ['order_id' => $event->orderId, 'payment_id' => $payment->id]);
        }
    }

    private function cancelPayment(EventEnvelope $event): void
    {
        $payment = $this->find($event->orderId);

        if ($payment === null) {
            // Remember the cancellation, in case OrderCreated is still waiting for a retry.
            Payment::create(['order_id' => $event->orderId, 'amount_cents' => 0, 'status' => PaymentStatus::Canceled]);

            return;
        }

        if ($payment->status === PaymentStatus::Paid) {
            // Compensation of a charge: the order failed after the money was taken.
            $payment->update(['status' => PaymentStatus::Refunded]);
            $this->emit(EventType::PAYMENT_REFUNDED, $event->orderId, [
                'payment_id' => $payment->id,
                'amount' => Money::fromCents($payment->amount_cents),
                'reason' => $event->data['reason'] ?? 'The order failed.',
            ]);
            Log::warning('Payment refunded', ['order_id' => $event->orderId, 'payment_id' => $payment->id]);

            return;
        }

        if (in_array($payment->status, [PaymentStatus::Created, PaymentStatus::Pending], true)) {
            $payment->update(['status' => PaymentStatus::Canceled]);
            $this->emit(EventType::PAYMENT_CANCELED, $event->orderId, ['payment_id' => $payment->id]);
            Log::info('Payment canceled', ['order_id' => $event->orderId, 'payment_id' => $payment->id]);
        }
    }

    private function recordFailure(EventEnvelope $event, string $reason): void
    {
        Payment::create([
            'order_id' => $event->orderId,
            'amount_cents' => max(0, Money::toCents($event->data['total_price'] ?? 0)),
            'status' => PaymentStatus::Failed,
            'failure_reason' => $reason,
        ]);
        $this->emit(EventType::PAYMENT_FAILED, $event->orderId, ['reason' => $reason]);
        Log::warning('Payment could not be created', ['order_id' => $event->orderId, 'reason' => $reason]);
    }

    private function find(string $orderId): ?Payment
    {
        return Payment::where('order_id', $orderId)->lockForUpdate()->first();
    }

    /** @param array<string, mixed> $data */
    private function emit(string $type, string $orderId, array $data): void
    {
        $this->outbox->add(EventEnvelope::create($type, $orderId, config('saga.service'), $data));
    }
}
