<?php

namespace App\Models;

use App\Enums\OrderStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Order extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => OrderStatus::class,
            'products' => 'array',
            'delivery_price_cents' => 'integer',
            'total_price_cents' => 'integer',
            'reservation_confirmed_at' => 'datetime',
            'pending_at' => 'datetime',
            'last_payment_success' => 'boolean',
        ];
    }
}
