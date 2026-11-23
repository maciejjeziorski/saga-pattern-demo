<?php

namespace App\Http\Controllers;

use App\Http\Requests\CreateOrderRequest;
use App\Http\Requests\ListOrdersRequest;
use App\Http\Requests\OrderStatisticsRequest;
use App\Http\Resources\OrderResource;
use App\Http\Resources\OrderSummaryResource;
use App\Models\Order;
use App\Realtime\OpenOrders;
use App\Services\CreateOrder;
use App\Statistics\OrderStatistics;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;
use OpenTelemetry\API\Trace\Span;

class OrderController extends Controller
{
    /**
     * The orders still in progress (CREATED or PENDING), newest first. Finished orders are not listed.
     * `?limit=` (1 to 100, default 100) caps the list; `total` counts all open orders.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $open = OpenOrders::query();
        $limit = max(1, min(100, $request->integer('limit', 100)));

        return OrderResource::collection((clone $open)->latest()->limit($limit)->get())
            ->additional(['total' => $open->count()]);
    }

    /**
     * All orders, newest first, one page at a time. The text filters match any part of the value:
     * the end of a UUIDv7 tells orders apart better than its beginning, which holds the time.
     */
    public function all(ListOrdersRequest $request): AnonymousResourceCollection
    {
        $filters = array_filter($request->validated(), fn ($value) => $value !== null);
        $query = Order::query();

        $textFilters = ['order_id' => 'id', 'customer_name' => 'customer_name', 'customer_email' => 'customer_email'];

        foreach ($textFilters as $filter => $column) {
            if (isset($filters[$filter])) {
                $this->whereContains($query, $column, $filters[$filter]);
            }
        }

        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        foreach (['total_min' => '>=', 'total_max' => '<='] as $filter => $operator) {
            if (isset($filters[$filter])) {
                $query->where('total_price_cents', $operator, Money::toCents($filters[$filter]));
            }
        }

        foreach (['created_from' => '>=', 'created_to' => '<='] as $filter => $operator) {
            if (isset($filters[$filter])) {
                $query->where('created_at', $operator, Carbon::parse($filters[$filter])->utc());
            }
        }

        if ($filters['exclude_load_tests'] ?? false) {
            $query->where('customer_email', '!=', ListOrdersRequest::LOAD_TEST_EMAIL);
        }

        return OrderSummaryResource::collection($query->latest()->orderByDesc('id')->paginate(
            (int) ($filters['per_page'] ?? ListOrdersRequest::DEFAULT_PAGE_SIZE),
            OrderSummaryResource::COLUMNS,
        ));
    }

    /** Counts, amounts, durations, failure causes, top products and a timeline of one period. */
    public function statistics(OrderStatisticsRequest $request): JsonResponse
    {
        $statistics = new OrderStatistics($request->period(), $request->boolean('exclude_load_tests'));

        return new JsonResponse($statistics->toArray());
    }

    /**
     * Matches rows whose column contains the text, taking `%` and `_` literally.
     *
     * @param Builder<Order> $query
     */
    private function whereContains(Builder $query, string $column, string $text): void
    {
        // "!" as the escape character behaves the same in MySQL and in SQLite, which the tests use.
        $pattern = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $text) . '%';
        $query->whereRaw($query->getQuery()->getGrammar()->wrap($column) . " like ? escape '!'", [$pattern]);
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
