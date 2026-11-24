<?php

namespace App\Statistics;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/** Figures about the payments created in one period, and about the attempts to pay them. */
final class PaymentStatistics
{
    private ?Carbon $from;

    public function __construct(private readonly Period $period)
    {
        $this->from = $period->start();
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $rows = Payment::query()
            ->when($this->from, fn (Builder $query) => $query->where('created_at', '>=', $this->from))
            ->toBase()
            ->selectRaw('status, count(*) as payments, sum(amount_cents) as cents')
            ->groupBy('status')
            ->get()
            ->keyBy('status');

        $byStatus = [];

        foreach (PaymentStatus::cases() as $status) {
            $byStatus[$status->value] = (int) ($rows[$status->value]->payments ?? 0);
        }

        $cents = fn (PaymentStatus $status): int => (int) ($rows[$status->value]->cents ?? 0);

        return [
            'period' => $this->period->value,
            'from' => $this->from?->toIso8601String(),
            'payments' => ['total' => array_sum($byStatus), 'by_status' => $byStatus],
            'amounts' => [
                // Paid and kept; money returned is counted only as refunded.
                'collected' => Money::fromCents($cents(PaymentStatus::Paid)),
                'refunded' => Money::fromCents($cents(PaymentStatus::Refunded)),
            ],
            'attempts' => $this->attempts(),
        ];
    }

    /** @return array<string, mixed> */
    private function attempts(): array
    {
        $rows = PaymentAttempt::query()
            ->when($this->from, fn (Builder $query) => $query->whereHas(
                'payment',
                fn (Builder $payment) => $payment->where('created_at', '>=', $this->from),
            ))
            ->toBase()
            ->selectRaw('payment_method, success, count(*) as attempts')
            ->groupBy('payment_method', 'success')
            ->get();

        $methods = [];

        foreach (PaymentMethod::cases() as $method) {
            $methods[$method->value] = ['method' => $method->value, 'accepted' => 0, 'rejected' => 0];
        }

        foreach ($rows as $row) {
            $methods[$row->payment_method][$row->success ? 'accepted' : 'rejected'] = (int) $row->attempts;
        }

        $accepted = array_sum(array_column($methods, 'accepted'));
        $total = $accepted + array_sum(array_column($methods, 'rejected'));

        return [
            'total' => $total,
            'accepted' => $accepted,
            'rejected' => $total - $accepted,
            'acceptance_rate' => $total === 0 ? null : round($accepted / $total * 100, 1),
            'by_method' => array_values($methods),
        ];
    }
}
