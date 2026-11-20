<?php

namespace App\Realtime;

use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;

/** The payments still in progress, as sent to the browser over WebSocket. */
final class OpenPayments
{
    public const CHANNEL = 'payments';

    /** Twice the most rows a page shows, so it rarely has to ask again as payments finish. */
    private const SNAPSHOT_ROWS = 200;

    /** @return Builder<Payment> */
    public static function query(): Builder
    {
        return Payment::whereIn('status', [PaymentStatus::Created, PaymentStatus::Pending]);
    }

    /** @return array{records: list<array<string, mixed>>, total: int} */
    public static function snapshot(): array
    {
        $records = self::query()->latest()->orderByDesc('id')->limit(self::SNAPSHOT_ROWS)->get();

        return [
            'records' => array_values($records->map(fn (Payment $payment) => self::row($payment))->all()),
            'total' => self::query()->count(),
        ];
    }

    /** @return array<string, mixed> */
    public static function row(Payment $payment): array
    {
        return [
            'payment_id' => $payment->id,
            'order_id' => $payment->order_id,
            'status' => $payment->status->value,
            'amount' => Money::fromCents($payment->amount_cents),
            'created_at' => $payment->created_at->toIso8601String(),
        ];
    }
}
