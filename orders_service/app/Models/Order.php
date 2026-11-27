<?php

namespace App\Models;

use App\Enums\OrderStatus;
use App\Realtime\AnnounceOrder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Order extends Model
{
    use HasUuids;

    protected $guarded = [];

    /** The live preview shows nothing that changes without the status. */
    protected static function booted(): void
    {
        static::created(fn (self $order) => AnnounceOrder::send($order));
        static::updated(function (self $order): void {
            if ($order->wasChanged('status')) {
                AnnounceOrder::send($order);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'status' => OrderStatus::class,
            'products' => 'array',
            'delivery_price_cents' => 'integer',
            'total_price_cents' => 'integer',
            'reservation_confirmed_at' => 'datetime',
            'pending_at' => 'datetime',
            'shipped_at' => 'datetime',
            'last_payment_success' => 'boolean',
        ];
    }
}
