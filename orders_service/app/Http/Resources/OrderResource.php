<?php

namespace App\Http\Resources;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Order */
class OrderResource extends JsonResource
{
    public static $wrap = null;

    public function toArray(Request $request): array
    {
        return [
            'order_id' => $this->id,
            'status' => $this->status->value,
            'customer_name' => $this->customer_name,
            'customer_email' => $this->customer_email,
            'products' => $this->products,
            'delivery_price' => Money::fromCents($this->delivery_price_cents),
            'total_price' => Money::fromCents($this->total_price_cents),
            // The link is only offered while the order can be paid.
            'payment' => in_array($this->status, [OrderStatus::Pending, OrderStatus::Paid], true) ? [
                'payment_id' => $this->payment_id,
                'payment_url' => $this->status === OrderStatus::Pending ? $this->payment_url : null,
            ] : null,
            'last_payment_attempt' => $this->last_payment_success === null ? null : [
                'success' => $this->last_payment_success,
                'payment_method' => $this->last_payment_method,
                'timestamp' => $this->last_payment_at,
                'failure_reason' => $this->last_payment_failure_reason,
            ],
            'failure_reason' => $this->failure_reason,
            'created_at' => $this->created_at->toIso8601String(),
            'updated_at' => $this->updated_at->toIso8601String(),
        ];
    }
}
