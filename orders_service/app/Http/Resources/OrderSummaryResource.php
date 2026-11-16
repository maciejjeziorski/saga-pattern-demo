<?php

namespace App\Http\Resources;

use App\Models\Order;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One row of the list of all orders. The rest of an order is read from GET /orders/{id}.
 *
 * @mixin Order
 */
class OrderSummaryResource extends JsonResource
{
    /** The columns toArray() needs, so that the list loads no others. */
    public const COLUMNS = [
        'id',
        'status',
        'customer_name',
        'customer_email',
        'total_price_cents',
        'failure_reason',
        'created_at',
    ];

    public static $wrap = null;

    public function toArray(Request $request): array
    {
        return [
            'order_id' => $this->id,
            'status' => $this->status->value,
            'customer_name' => $this->customer_name,
            'customer_email' => $this->customer_email,
            'total_price' => Money::fromCents($this->total_price_cents),
            'failure_reason' => $this->failure_reason,
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
