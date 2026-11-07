<?php

namespace App\Http\Controllers;

use App\Http\Requests\CreateOrderRequest;
use App\Enums\OrderStatus;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use App\Services\CreateOrder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use OpenTelemetry\API\Trace\Span;

class OrderController extends Controller
{
    /**
     * The orders still in progress (CREATED or PENDING), newest first. Finished orders are not listed.
     * `?limit=` (1 to 100, default 100) caps the list; `total` counts all open orders.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $open = Order::whereIn('status', [OrderStatus::Created, OrderStatus::Pending]);
        $limit = max(1, min(100, $request->integer('limit', 100)));

        return OrderResource::collection((clone $open)->latest()->limit($limit)->get())
            ->additional(['total' => $open->count()]);
    }

    public function store(CreateOrderRequest $request, CreateOrder $createOrder): JsonResponse
    {
        $order = $createOrder($request->toData());

        Span::getCurrent()->setAttribute('saga.order_id', $order->id);

        return (new OrderResource($order))
            ->response()
            ->setStatusCode(201)
            ->header('Location', url("/orders/{$order->id}"));
    }

    public function show(string $order): OrderResource
    {
        Span::getCurrent()->setAttribute('saga.order_id', $order);

        return new OrderResource(Order::findOrFail($order));
    }
}
