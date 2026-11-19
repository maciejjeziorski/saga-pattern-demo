<?php

namespace App\Realtime;

use App\Enums\OrderStatus;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use Illuminate\Support\Arr;
use Illuminate\Database\Eloquent\Builder;

/** The orders still in progress, as sent to the browser over WebSocket. */
final class OpenOrders
{
    public const CHANNEL = 'orders';

    /** Twice the most rows a page shows, so it rarely has to ask again as orders finish. */
    private const SNAPSHOT_ROWS = 200;

    /** @return Builder<Order> */
    public static function query(): Builder
    {
        return Order::whereIn('status', [OrderStatus::Created, OrderStatus::Pending]);
    }

    /** @return array{records: list<array<string, mixed>>, total: int} */
    public static function snapshot(): array
    {
        $records = self::query()->latest()->orderByDesc('id')->limit(self::SNAPSHOT_ROWS)->get();

        return [
            'records' => array_values($records->map(fn (Order $order) => self::row($order))->all()),
            'total' => self::query()->count(),
        ];
    }

    /**
     * What the live preview shows of one order. No more than that: the channel is public.
     *
     * @return array<string, mixed>
     */
    public static function row(Order $order): array
    {
        return Arr::only(
            (new OrderResource($order))->resolve(),
            ['order_id', 'status', 'customer_name', 'total_price', 'expires_at', 'created_at'],
        );
    }
}
