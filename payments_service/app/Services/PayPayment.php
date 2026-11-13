<?php

namespace App\Services;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Exceptions\PaymentNotPayable;
use App\Messaging\EventEnvelope;
use App\Messaging\EventType;
use App\Messaging\Outbox;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

final class PayPayment
{
    public function __construct(
        private readonly PaymentGateway $gateway,
        private readonly Outbox $outbox,
    ) {
    }

    public function __invoke(string $paymentId, int $amountCents, PaymentMethod $method): PaymentAttempt
    {
        return DB::transaction(function () use ($paymentId, $amountCents, $method): PaymentAttempt {
            // The lock stops two simultaneous requests from charging twice.
            $payment = Payment::lockForUpdate()->findOrFail($paymentId);

            if ($payment->status !== PaymentStatus::Pending) {
                throw new PaymentNotPayable($payment->status);
            }

            if ($amountCents !== $payment->amount_cents) {
                throw ValidationException::withMessages(['amount' => 'The amount does not match the payment.']);
            }

            $declineReason = $this->gateway->charge($amountCents, $method);
            $success = $declineReason === null;

            $attempt = $payment->attempts()->create([
                'success' => $success,
                'payment_method' => $method->value,
                'failure_reason' => $declineReason,
                'attempted_at' => EventEnvelope::now(),
            ]);

            if ($success) {
                $payment->update(['status' => PaymentStatus::Paid]);
            }

            $this->outbox->add(EventEnvelope::create(
                $success ? EventType::PAYMENT_ACCEPTED : EventType::PAYMENT_REJECTED,
                $payment->order_id,
                config('saga.service'),
                [
                    'payment_id' => $payment->id,
                    'amount' => Money::fromCents($amountCents),
                    'payment_method' => $method->value,
                    'attempted_at' => $attempt->attempted_at,
                ] + ($success ? [] : ['failure_reason' => $declineReason]),
            ));

            Log::info($success ? 'Payment accepted' : 'Payment rejected', [
                'order_id' => $payment->order_id,
                'payment_id' => $payment->id,
                'payment_method' => $method->value,
            ]);

            return $attempt->setRelation('payment', $payment);
        });
    }
}
