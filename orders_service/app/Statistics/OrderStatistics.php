<?php

namespace App\Statistics;

use App\Enums\OrderStatus;
use App\Http\Requests\ListOrdersRequest;
use App\Models\Order;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/** Figures about the orders created in one period, computed from the database on every call. */
final class OrderStatistics
{
    /** Durations and products are read row by row, so only from this many of the newest orders. */
    public const SAMPLE_SIZE = 1000;

    /** The longest timeline of all time, in days. */
    private const MAX_DAYS = 90;

    private const TOP_PRODUCTS = 8;

    /**
     * Why an order failed, recognised by the beginning of its failure_reason. Orders that failed
     * before the reservation events were renamed still carry the old names.
     */
    private const CAUSES = [
        'payment_timeout' => ['Timeout: the payment'],
        'creation_timeout' => ['Timeout: the stock'],
        'payment_failed' => ['PaymentFailed:'],
        'reservation_failed' => ['ReservationFailed:', 'ProductsReservationFailed:'],
        'products_unavailable' => ['ReservationUnavailable:', 'ProductsReservationUnavailable:'],
    ];

    private ?Carbon $from;

    public function __construct(private readonly Period $period, private readonly bool $excludeLoadTests)
    {
        $this->from = $period->start();
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $statuses = $this->statuses();
        $count = fn (OrderStatus $status): int => $statuses[$status->value]['count'] ?? 0;
        $cents = fn (OrderStatus $status): int => $statuses[$status->value]['cents'] ?? 0;

        $completed = $count(OrderStatus::Paid);
        $failed = $count(OrderStatus::Failed);
        $finished = $completed + $failed;

        return [
            'period' => $this->period->value,
            'from' => $this->from?->toIso8601String(),
            'generated_at' => Carbon::now('UTC')->toIso8601String(),
            'totals' => [
                'orders' => array_sum(array_column($statuses, 'count')),
                'created' => $count(OrderStatus::Created),
                'pending' => $count(OrderStatus::Pending),
                'completed' => $completed,
                'failed' => $failed,
            ],
            // Of the finished orders; those in progress have no outcome yet.
            'success_rate' => $finished === 0 ? null : round($completed / $finished * 100, 1),
            'amounts' => [
                'completed' => Money::fromCents($cents(OrderStatus::Paid)),
                'in_progress' => Money::fromCents($cents(OrderStatus::Created) + $cents(OrderStatus::Pending)),
                'failed' => Money::fromCents($cents(OrderStatus::Failed)),
                'average_completed' => $completed === 0
                    ? null
                    : Money::fromCents((int) round($cents(OrderStatus::Paid) / $completed)),
            ],
            'durations' => $this->durations(),
            'failures' => $this->failures(),
            'products' => $this->products(),
            'timeline' => $this->timeline(),
        ];
    }

    /** @return Builder<Order> */
    private function orders(): Builder
    {
        return Order::query()
            ->when($this->from, fn (Builder $query) => $query->where('created_at', '>=', $this->from))
            ->when($this->excludeLoadTests, fn (Builder $query) => $query
                ->where('customer_email', '!=', ListOrdersRequest::LOAD_TEST_EMAIL));
    }

    /** @return array<string, array{count: int, cents: int}> */
    private function statuses(): array
    {
        $rows = $this->orders()->toBase()
            ->selectRaw('status, count(*) as orders, sum(total_price_cents) as cents')
            ->groupBy('status')
            ->get();

        $statuses = [];

        foreach ($rows as $row) {
            $statuses[$row->status] = ['count' => (int) $row->orders, 'cents' => (int) $row->cents];
        }

        return $statuses;
    }

    /**
     * The failed orders by cause, the most frequent first.
     *
     * @return list<array{cause: string, count: int}>
     */
    private function failures(): array
    {
        $cases = '';
        $bindings = [];

        foreach (self::CAUSES as $cause => $prefixes) {
            foreach ($prefixes as $prefix) {
                $cases .= 'when failure_reason like ? then ? ';
                array_push($bindings, $prefix . '%', $cause);
            }
        }

        $rows = $this->orders()->toBase()
            ->where('status', OrderStatus::Failed->value)
            ->selectRaw("case {$cases}else 'other' end as cause, count(*) as orders", $bindings)
            ->groupBy('cause')
            ->orderByDesc('orders')
            ->orderBy('cause')
            ->get();

        return array_values($rows->map(fn (object $row) => [
            'cause' => (string) $row->cause,
            'count' => (int) $row->orders,
        ])->all());
    }

    /**
     * Seconds from creation to PENDING and to PAID, of the newest completed orders.
     *
     * @return array<string, mixed>
     */
    private function durations(): array
    {
        $paid = $this->orders()
            ->where('status', OrderStatus::Paid->value)
            ->latest()
            ->limit(self::SAMPLE_SIZE)
            ->get(['id', 'created_at', 'pending_at', 'last_payment_at']);

        $toPayable = [];
        $toPaid = [];

        foreach ($paid as $order) {
            if ($order->pending_at !== null) {
                $toPayable[] = (int) $order->created_at->diffInSeconds($order->pending_at, true);
            }

            // The accepted attempt is the last one of a PAID order.
            if ($order->last_payment_at !== null) {
                $toPaid[] = (int) $order->created_at->diffInSeconds(Carbon::parse($order->last_payment_at), true);
            }
        }

        return [
            'sample' => $paid->count(),
            'to_payable' => $this->percentiles($toPayable),
            'to_paid' => $this->percentiles($toPaid),
        ];
    }

    /**
     * @param list<int> $values
     *
     * @return array{median: int, p95: int}|null
     */
    private function percentiles(array $values): ?array
    {
        if ($values === []) {
            return null;
        }

        sort($values);
        // Nearest rank: the smallest value that is not below the given share of all values.
        $at = fn (float $share): int => $values[(int) ceil($share * count($values)) - 1];

        return ['median' => $at(0.5), 'p95' => $at(0.95)];
    }

    /**
     * The most ordered products among the newest orders, whatever became of them.
     *
     * @return array<string, mixed>
     */
    private function products(): array
    {
        $orders = $this->orders()->latest()->limit(self::SAMPLE_SIZE)->get(['id', 'products']);
        $products = [];

        foreach ($orders as $order) {
            $seen = [];

            foreach ($order->products as $line) {
                $name = (string) $line['product'];
                $products[$name] ??= ['orders' => 0, 'units' => 0, 'cents' => 0];
                $products[$name]['units'] += (int) $line['count'];
                $products[$name]['cents'] += (int) $line['count'] * Money::toCents($line['unit_price']);

                if (! isset($seen[$name])) {
                    $products[$name]['orders']++;
                    $seen[$name] = true;
                }
            }
        }

        uasort($products, fn (array $a, array $b) => $b['units'] <=> $a['units']);
        $items = [];

        foreach (array_slice($products, 0, self::TOP_PRODUCTS, true) as $name => $product) {
            $items[] = [
                // A numeric product name became an integer key.
                'product' => (string) $name,
                'orders' => $product['orders'],
                'units' => $product['units'],
                'value' => Money::fromCents($product['cents']),
            ];
        }

        return ['sample' => $orders->count(), 'items' => $items];
    }

    /**
     * The orders by the time of their creation (UTC) and their status now. Steps without orders are included.
     *
     * @return array<string, mixed>
     */
    private function timeline(): array
    {
        $unit = $this->period->unit();
        $now = Carbon::now('UTC');
        $start = $this->from;

        if ($start === null) {
            $first = $this->orders()->oldest()->first(['id', 'created_at']);

            if ($first === null) {
                return ['unit' => $unit, 'buckets' => []];
            }

            $start = $first->created_at->copy()->utc()->startOfDay()
                ->max($now->copy()->startOfDay()->subDays(self::MAX_DAYS - 1));
        }

        // The leading characters of "YYYY-MM-DD HH:MM:SS" name the step, in MySQL and in SQLite.
        [$length, $format] = match ($unit) {
            'minute' => [16, 'Y-m-d H:i'],
            'hour' => [13, 'Y-m-d H'],
            default => [10, 'Y-m-d'],
        };

        $buckets = [];

        for ($time = $start->copy(); $time <= $now; $time->add($unit, 1)) {
            $buckets[$time->format($format)] = [
                'start' => $time->toIso8601String(),
                'completed' => 0,
                'in_progress' => 0,
                'failed' => 0,
            ];
        }

        $rows = $this->orders()->toBase()
            ->where('created_at', '>=', $start)
            ->selectRaw("substr(created_at, 1, {$length}) as bucket, status, count(*) as orders")
            ->groupBy('bucket', 'status')
            ->get();

        foreach ($rows as $row) {
            $outcome = match (OrderStatus::from($row->status)) {
                OrderStatus::Paid => 'completed',
                OrderStatus::Failed => 'failed',
                OrderStatus::Created, OrderStatus::Pending => 'in_progress',
            };

            if (isset($buckets[$row->bucket])) {
                $buckets[$row->bucket][$outcome] += (int) $row->orders;
            }
        }

        return ['unit' => $unit, 'buckets' => array_values($buckets)];
    }
}
