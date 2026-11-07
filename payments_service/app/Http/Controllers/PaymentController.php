<?php

namespace App\Http\Controllers;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Http\Requests\PayRequest;
use App\Models\Payment;
use App\Services\PayPayment;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenTelemetry\API\Trace\Span;

class PaymentController extends Controller
{
    /**
     * The payments still in progress (CREATED or PENDING), newest first. Finished payments are not listed.
     * `?limit=` (1 to 100, default 100) caps the list; `total` counts all open payments.
     */
    public function index(Request $request): JsonResponse
    {
        $open = Payment::whereIn('status', [PaymentStatus::Created, PaymentStatus::Pending]);
        $limit = max(1, min(100, $request->integer('limit', 100)));

        return new JsonResponse([
            'data' => (clone $open)->latest()->limit($limit)->get()->map(fn (Payment $payment) => [
                'payment_id' => $payment->id,
                'order_id' => $payment->order_id,
                'status' => $payment->status->value,
                'amount' => Money::fromCents($payment->amount_cents),
                'created_at' => $payment->created_at->toIso8601String(),
            ])->all(),
            'total' => $open->count(),
        ]);
    }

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
