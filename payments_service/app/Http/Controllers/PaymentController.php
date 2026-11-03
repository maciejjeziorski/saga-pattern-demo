<?php

namespace App\Http\Controllers;

use App\Enums\PaymentMethod;
use App\Http\Requests\PayRequest;
use App\Services\PayPayment;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use OpenTelemetry\API\Trace\Span;

class PaymentController extends Controller
{
    /** 200 when the gateway accepts the payment, 402 when it declines it. */
    public function pay(PayRequest $request, string $payment, PayPayment $pay): JsonResponse
    {
        Span::getCurrent()->setAttribute('saga.payment_id', $payment);

        $attempt = $pay(
            $payment,
            Money::toCents($request->validated('amount')),
            PaymentMethod::from($request->validated('payment_method')),
        );

        Span::getCurrent()->setAttribute('saga.order_id', $attempt->payment->order_id);

        return new JsonResponse([
            'payment_id' => $attempt->payment->id,
            'order_id' => $attempt->payment->order_id,
            'success' => $attempt->success,
            'status' => $attempt->payment->status->value,
            'amount' => Money::fromCents($attempt->payment->amount_cents),
            'payment_method' => $attempt->payment_method,
            'timestamp' => $attempt->attempted_at,
            'failure_reason' => $attempt->failure_reason,
        ], $attempt->success ? 200 : 402);
    }
}
