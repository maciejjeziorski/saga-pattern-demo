<?php

namespace App\Services;

use App\Data\CreateOrderData;
use App\Data\ProductLine;
use App\Enums\OrderStatus;
use App\Messaging\EventEnvelope;
use App\Messaging\EventType;
use App\Messaging\Outbox;
use App\Models\Order;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class CreateOrder
{
    public function __construct(private readonly Outbox $outbox)
    {
    }

    public function __invoke(CreateOrderData $data): Order
    {
        $order = DB::transaction(function () use ($data): Order {
            $products = array_map(fn (ProductLine $line) => $line->toArray(), $data->products);

            $order = Order::create([
                'status' => OrderStatus::Created,
                'customer_name' => $data->customerName,
                'customer_email' => $data->customerEmail,
                'products' => $products,
                'delivery_price_cents' => $data->deliveryPriceCents,
                'total_price_cents' => $data->totalPriceCents,
            ]);

            $this->outbox->add(EventEnvelope::create(EventType::ORDER_CREATED, $order->id, config('saga.service'), [
                'customer_name' => $data->customerName,
                'customer_email' => $data->customerEmail,
                'products' => $products,
                'delivery_price' => Money::fromCents($data->deliveryPriceCents),
                'total_price' => Money::fromCents($data->totalPriceCents),
            ]));

            return $order;
        });

        Log::info('Order created', ['order_id' => $order->id, 'status' => $order->status->value]);

        return $order;
    }
}
