<?php

namespace App\Http\Controllers;

use App\Http\Requests\CreateOrderRequest;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use App\Services\CreateOrder;
use Illuminate\Http\JsonResponse;
use OpenTelemetry\API\Trace\Span;

class OrderController extends Controller
{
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
