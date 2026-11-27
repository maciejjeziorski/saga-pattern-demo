<?php

namespace Tests\Feature;

use App\Messaging\EventEnvelope;
use App\Messaging\EventType;
use App\Messaging\Outbox;
use App\Models\Order;
use App\Services\SagaEventHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OrderSagaTest extends TestCase
{
    use RefreshDatabase;

    private function createOrder(): string
    {
        return $this->postJson('/orders/create', [
            'customer_name' => 'Jane',
            'customer_email' => 'jane@example.com',
            'products' => [['product' => 'mouse', 'count' => 2, 'unit_price' => 19.99]],
            'delivery_price' => 10,
            'total_price' => 49.98,
        ])->assertCreated()->assertJsonPath('status', 'CREATED')->json('order_id');
    }

    private function receive(
        string $type,
        string $orderId,
        array $data = [],
        ?EventEnvelope $event = null,
    ): EventEnvelope {
        $event ??= EventEnvelope::create($type, $orderId, 'test', $data);
        app(SagaEventHandler::class)->handle($event);

        return $event;
    }

    /** @return list<string> */
    private function emitted(): array
    {
        return array_values(array_map(fn (EventEnvelope $e) => $e->eventType, app(Outbox::class)->pending(100)));
    }

    private const PAYMENT = [
        'payment_id' => '9b7e6f0a-0000-4000-8000-000000000001',
        'payment_url' => 'http://pay.test/1',
    ];

    public static function arrivalOrders(): array
    {
        return [
            'reservation first' => [[EventType::PRODUCTS_RESERVATION_CONFIRMED, EventType::PAYMENT_CREATED]],
            'payment first' => [[EventType::PAYMENT_CREATED, EventType::PRODUCTS_RESERVATION_CONFIRMED]],
        ];
    }

    #[DataProvider('arrivalOrders')]
    public function testItBecomesPendingOnlyAfterBothConfirmations(array $types): void
    {
        $id = $this->createOrder();

        $this->receive($types[0], $id, self::PAYMENT);
        $this->getJson("/orders/{$id}")->assertJsonPath('status', 'CREATED')->assertJsonPath('payment', null);

        $second = $this->receive($types[1], $id, self::PAYMENT);
        $this->receive($types[1], $id, event: $second); // redelivery

        $this->getJson("/orders/{$id}")
            ->assertJsonPath('status', 'PENDING')
            ->assertJsonPath('payment.payment_url', self::PAYMENT['payment_url']);
        $this->assertSame([EventType::ORDER_CREATED, EventType::ORDER_PENDING], $this->emitted());
    }

    public function testAFailureWinsOverALateConfirmationAndIsAnnouncedOnce(): void
    {
        $id = $this->createOrder();

        $this->receive(EventType::PRODUCTS_RESERVATION_FAILED, $id, ['reason' => 'out of stock']);
        $this->receive(EventType::PAYMENT_CREATED, $id, self::PAYMENT);
        $this->receive(EventType::PAYMENT_FAILED, $id, ['reason' => 'too large']);

        $this->getJson("/orders/{$id}")->assertJsonPath('status', 'FAILED')->assertJsonPath('payment', null);
        $this->assertSame([EventType::ORDER_CREATED, EventType::ORDER_FAILED], $this->emitted());
    }

    public function testRejectionAllowsARetryAndOldEventsDoNotOverwriteNewerOnes(): void
    {
        $id = $this->createOrder();
        $this->receive(EventType::PRODUCTS_RESERVATION_CONFIRMED, $id);
        $this->receive(EventType::PAYMENT_CREATED, $id, self::PAYMENT);

        $rejected = EventEnvelope::create(
            EventType::PAYMENT_REJECTED,
            $id,
            'test',
            ['payment_method' => 'card', 'failure_reason' => 'declined'],
        );
        $this->receive($rejected->eventType, $id, event: $rejected);
        $this->getJson("/orders/{$id}")
            ->assertJsonPath('status', 'PENDING')
            ->assertJsonPath('last_payment_attempt.success', false)
            ->assertJsonPath('last_payment_attempt.failure_reason', 'declined');

        $this->receive(EventType::PAYMENT_ACCEPTED, $id, ['payment_method' => 'blik']);
        // A different event carrying the earlier timestamp arrives late.
        $late = new EventEnvelope(
            '9b7e6f0a-0000-4000-8000-000000000002',
            $rejected->eventType,
            $id,
            $rejected->timestamp,
            'test',
            $rejected->data,
        );
        $this->receive($late->eventType, $id, event: $late);

        $this->getJson("/orders/{$id}")
            ->assertJsonPath('status', 'PAID')
            ->assertJsonPath('last_payment_attempt.success', true)
            ->assertJsonPath('last_payment_attempt.payment_method', 'blik');
    }

    private function pending(): string
    {
        $id = $this->createOrder();
        $this->receive(EventType::PRODUCTS_RESERVATION_CONFIRMED, $id);
        $this->receive(EventType::PAYMENT_CREATED, $id, self::PAYMENT);

        return $id;
    }

    public static function completionOrders(): array
    {
        return [
            'payment first' => [[EventType::PAYMENT_ACCEPTED, EventType::PRODUCTS_RESERVATION_SHIPPED]],
            'shipment first' => [[EventType::PRODUCTS_RESERVATION_SHIPPED, EventType::PAYMENT_ACCEPTED]],
        ];
    }

    #[DataProvider('completionOrders')]
    public function testAPaidAndShippedOrderIsCompletedOnce(array $types): void
    {
        $id = $this->pending();

        $this->receive($types[0], $id, ['payment_method' => 'card']);
        $this->assertNotContains(EventType::ORDER_COMPLETED, $this->emitted());

        $second = $this->receive($types[1], $id, ['payment_method' => 'card']);
        $this->receive($types[1], $id, event: $second); // redelivery
        $this->receive(EventType::PRODUCTS_RESERVATION_SHIPPED, $id); // duplicate shipment

        $this->getJson("/orders/{$id}")->assertJsonPath('status', 'PAID');
        $this->assertSame(
            [EventType::ORDER_CREATED, EventType::ORDER_PENDING, EventType::ORDER_COMPLETED],
            $this->emitted(),
        );
    }

    public function testAShippedOrderIsNotCancelledWhileThePaymentEventIsOnItsWay(): void
    {
        config(['saga.payment_timeout' => 60]);
        $id = $this->pending();
        $this->receive(EventType::PRODUCTS_RESERVATION_SHIPPED, $id);

        $this->travel(61)->seconds();
        app(SagaEventHandler::class)->expireOverdue();

        $this->getJson("/orders/{$id}")->assertJsonPath('status', 'PENDING');
    }

    public function testAFailedOrderIsNotCompletedByALateShipment(): void
    {
        $id = $this->createOrder();
        $this->receive(EventType::PRODUCTS_RESERVATION_FAILED, $id, ['reason' => 'none left']);
        $this->receive(EventType::PRODUCTS_RESERVATION_SHIPPED, $id);

        $this->assertNotContains(EventType::ORDER_COMPLETED, $this->emitted());
    }

    public function testUnavailableProductsCancelAPaidOrder(): void
    {
        $id = $this->pending();
        $this->receive(EventType::PAYMENT_ACCEPTED, $id, ['payment_method' => 'card']);
        $this->getJson("/orders/{$id}")->assertJsonPath('status', 'PAID');

        $event = $this->receive(EventType::PRODUCTS_RESERVATION_UNAVAILABLE, $id, ['reason' => 'broken']);
        $this->receive($event->eventType, $id, event: $event); // redelivery
        $this->receive(EventType::PRODUCTS_RESERVATION_UNAVAILABLE, $id, ['reason' => 'broken']); // duplicate failure

        $this->getJson("/orders/{$id}")->assertJsonPath('status', 'FAILED');
        $this->assertSame(
            [EventType::ORDER_CREATED, EventType::ORDER_PENDING, EventType::ORDER_FAILED],
            $this->emitted(),
        );
    }

    public function testUnavailableProductsArrivingBeforeThePaymentEventStillFailTheOrder(): void
    {
        $id = $this->pending();
        $this->receive(EventType::PRODUCTS_RESERVATION_UNAVAILABLE, $id, ['reason' => 'broken']);
        $this->receive(EventType::PAYMENT_ACCEPTED, $id, ['payment_method' => 'card']);

        $this->getJson("/orders/{$id}")->assertJsonPath('status', 'FAILED');
        $this->assertSame(1, array_count_values($this->emitted())[EventType::ORDER_FAILED]);
    }

    public function testAnOrderNotConfirmedInTimeIsCancelled(): void
    {
        config(['saga.creation_timeout' => 30]);
        $id = $this->createOrder();

        $this->travel(31)->seconds();
        app(SagaEventHandler::class)->expireOverdue();
        app(SagaEventHandler::class)->expireOverdue();

        $this->getJson("/orders/{$id}")->assertJsonPath('status', 'FAILED');
        $this->assertSame(1, array_count_values($this->emitted())[EventType::ORDER_FAILED]);

        // A reply that arrives after the timeout does not revive the order.
        $this->receive(EventType::PAYMENT_CREATED, $id, self::PAYMENT);
        $this->getJson("/orders/{$id}")->assertJsonPath('status', 'FAILED');
    }

    public function testAnOrderIsNotCancelledBeforeTheCreationTimeout(): void
    {
        config(['saga.creation_timeout' => 30]);
        $id = $this->createOrder();

        $this->travel(29)->seconds();
        app(SagaEventHandler::class)->expireOverdue();

        $this->getJson("/orders/{$id}")->assertJsonPath('status', 'CREATED');
    }

    public function testAnUnpaidOrderIsCancelledAfterThePaymentTimeoutButAPaidOneIsNot(): void
    {
        config(['saga.creation_timeout' => 1000, 'saga.payment_timeout' => 60]);
        $unpaid = $this->pending();
        $paid = $this->pending();
        $this->receive(EventType::PAYMENT_ACCEPTED, $paid, ['payment_method' => 'card']);

        $this->travel(59)->seconds();
        app(SagaEventHandler::class)->expireOverdue();
        $this->getJson("/orders/{$unpaid}")->assertJsonPath('status', 'PENDING');

        $this->travel(2)->seconds();
        app(SagaEventHandler::class)->expireOverdue();
        $this->getJson("/orders/{$unpaid}")->assertJsonPath('status', 'FAILED');
        $this->getJson("/orders/{$paid}")->assertJsonPath('status', 'PAID');
    }

    public function testTheListShowsOnlyOrdersInProgress(): void
    {
        $created = $this->createOrder();
        $pending = $this->pending();
        $paid = $this->pending();
        $this->receive(EventType::PAYMENT_ACCEPTED, $paid, ['payment_method' => 'card']);
        $failed = $this->createOrder();
        $this->receive(EventType::PAYMENT_FAILED, $failed, ['reason' => 'too large']);

        $response = $this->getJson('/orders')->assertOk();

        $this->assertEqualsCanonicalizing([$created, $pending], $response->json('data.*.order_id'));
        $this->assertNotNull($response->json('data.0.expires_at'));

        $this->getJson('/orders?limit=1')->assertJsonCount(1, 'data')->assertJsonPath('total', 2);
    }

    public function testAllOrdersArePaginatedNewestFirst(): void
    {
        $ids = [];

        for ($i = 0; $i < 6; $i++) {
            $ids[] = $this->createOrder();
            $this->travel(1)->seconds();
        }

        $this->getJson('/orders/all')->assertOk()->assertJsonCount(6, 'data')->assertJsonPath('meta.per_page', 20);

        $this->getJson('/orders/all?per_page=5&page=2')
            ->assertJsonPath('meta.total', 6)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('data.*.order_id', [$ids[0]]);

        $this->getJson('/orders/all?per_page=7')->assertUnprocessable()->assertJsonValidationErrors('per_page');
    }

    public function testAllOrdersCanBeFiltered(): void
    {
        $failed = $this->createOrder();
        $this->receive(EventType::PAYMENT_FAILED, $failed, ['reason' => 'too large']);
        $created = $this->createOrder();

        $matches = fn (array $filters) => $this->getJson('/orders/all?' . http_build_query($filters))
            ->assertOk()
            ->json('data.*.order_id');

        $this->assertSame([$failed], $matches(['status' => 'FAILED']));
        $this->assertSame([$created], $matches(['order_id' => substr($created, -12)]));
        $this->assertCount(2, $matches(['customer_name' => 'an', 'customer_email' => 'jane@']));
        $this->assertSame([], $matches(['customer_name' => '%']));
        $this->assertSame([], $matches(['customer_email' => 'j_ne']));
        $this->assertCount(2, $matches(['total_min' => 49.98, 'total_max' => 49.98]));
        $this->assertSame([], $matches(['total_min' => 49.99]));
        $this->assertCount(2, $matches(['created_from' => now()->subMinute()->toIso8601String()]));
        $this->assertSame([], $matches(['created_to' => now()->subMinute()->toIso8601String()]));
    }

    public function testTheListOfAllOrdersLeavesTheDetailsOut(): void
    {
        $this->createOrder();

        $this->getJson('/orders/all')
            ->assertJsonPath('data.0.total_price', 49.98)
            ->assertJsonMissingPath('data.0.products')
            ->assertJsonMissingPath('data.0.payment');
    }

    public function testLoadTestOrdersCanBeExcluded(): void
    {
        $real = $this->createOrder();
        $load = $this->createOrder();
        Order::whereKey($load)->update(['customer_email' => 'load@example.com']);

        $this->getJson('/orders/all')->assertJsonPath('meta.total', 2);
        $this->getJson('/orders/all?exclude_load_tests=0')->assertJsonPath('meta.total', 2);
        $this->getJson('/orders/all?exclude_load_tests=1')->assertJsonPath('data.*.order_id', [$real]);
    }

    public function testItRejectsAWrongTotal(): void
    {
        $this->postJson('/orders/create', [
            'customer_name' => 'Jane',
            'customer_email' => 'jane@example.com',
            'products' => [['product' => 'mouse', 'count' => 1, 'unit_price' => 5]],
            'delivery_price' => 0,
            'total_price' => 4,
        ])->assertUnprocessable()->assertJsonValidationErrors('total_price');
    }
}
