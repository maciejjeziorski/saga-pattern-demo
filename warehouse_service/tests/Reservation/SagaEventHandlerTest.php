<?php

namespace App\Tests\Reservation;

use App\Messaging\EventEnvelope;
use App\Messaging\EventType;
use App\Messaging\Outbox;
use App\Reservation\SagaEventHandler;
use Doctrine\DBAL\Connection;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** Runs against the PostgreSQL test database; every test is rolled back. */
final class SagaEventHandlerTest extends KernelTestCase
{
    private const ORDER = '9b7e6f0a-0000-4000-8000-0000000000bb';

    private Connection $db;

    protected function setUp(): void
    {
        $this->db = self::getContainer()->get(Connection::class);

        // Never write to the development database.
        $database = $this->db->fetchOne('SELECT current_database()');
        self::assertStringEndsWith('_test', $database);

        $this->db->beginTransaction();
        $this->db->insert('stock', ['product' => 'test-widget', 'available' => 10]);
        $this->db->insert('stock', ['product' => 'test-gadget', 'available' => 1]);
    }

    protected function tearDown(): void
    {
        while (isset($this->db) && $this->db->isTransactionActive()) {
            $this->db->rollBack();
        }

        parent::tearDown();
    }

    public function testItReservesStockAndAddsRepeatedLinesTogether(): void
    {
        $this->orderCreated([['product' => 'Test-Widget', 'count' => 2], ['product' => ' test-widget ', 'count' => 1]]);

        self::assertSame([7, 3], $this->stock('test-widget'));
        self::assertSame('CONFIRMED', $this->reservationStatus());
        self::assertSame([EventType::PRODUCTS_RESERVATION_CONFIRMED], $this->emitted());
    }

    public function testNothingIsReservedWhenOneProductIsShort(): void
    {
        $this->orderCreated([['product' => 'test-widget', 'count' => 2], ['product' => 'test-gadget', 'count' => 2]]);

        self::assertSame([10, 0], $this->stock('test-widget'));
        self::assertSame([1, 0], $this->stock('test-gadget'));
        self::assertSame('FAILED', $this->reservationStatus());
        self::assertSame([EventType::PRODUCTS_RESERVATION_FAILED], $this->emitted());
    }

    public function testAnUnknownProductFailsTheReservation(): void
    {
        $this->orderCreated([['product' => 'unicorn', 'count' => 1]]);

        self::assertSame('FAILED', $this->reservationStatus());
        self::assertSame([EventType::PRODUCTS_RESERVATION_FAILED], $this->emitted());
    }

    public function testAnInvalidProductLineFailsTheReservation(): void
    {
        $this->orderCreated([['product' => 'test-widget', 'count' => 0]]);

        self::assertSame([10, 0], $this->stock('test-widget'));
        self::assertSame([EventType::PRODUCTS_RESERVATION_FAILED], $this->emitted());
    }

    public function testARedeliveredEventReservesOnlyOnce(): void
    {
        $event = $this->orderCreated([['product' => 'test-widget', 'count' => 2]]);
        $this->handler()->handle($event);

        self::assertSame([8, 2], $this->stock('test-widget'));
        self::assertSame([EventType::PRODUCTS_RESERVATION_CONFIRMED], $this->emitted());
    }

    public function testOrderFailedReleasesTheStockOnce(): void
    {
        $this->orderCreated([['product' => 'test-widget', 'count' => 2]]);
        $this->receive(EventType::ORDER_FAILED);
        $this->receive(EventType::ORDER_FAILED);

        self::assertSame([10, 0], $this->stock('test-widget'));
        self::assertSame('CANCELED', $this->reservationStatus());
        self::assertSame(
            [EventType::PRODUCTS_RESERVATION_CONFIRMED, EventType::PRODUCTS_RESERVATION_CANCELED],
            $this->emitted(),
        );
    }

    public function testOrderFailedArrivingFirstPreventsAReservation(): void
    {
        $this->receive(EventType::ORDER_FAILED);
        $this->orderCreated([['product' => 'test-widget', 'count' => 2]]);

        self::assertSame([10, 0], $this->stock('test-widget'));
        self::assertSame('CANCELED', $this->reservationStatus());
        self::assertSame([], $this->emitted());
    }

    public function testPaymentAcceptedShipsTheReservationOnce(): void
    {
        $this->orderCreated([['product' => 'test-widget', 'count' => 2]]);
        $this->receive(EventType::PAYMENT_ACCEPTED);
        $this->receive(EventType::PAYMENT_ACCEPTED);

        self::assertSame([8, 0], $this->stock('test-widget'));
        self::assertSame('SHIPPED', $this->reservationStatus());
        self::assertSame(
            [EventType::PRODUCTS_RESERVATION_CONFIRMED, EventType::PRODUCTS_RESERVATION_SHIPPED],
            $this->emitted(),
        );
    }

    public function testPaidProductsThatTurnOutUnavailableAreWrittenOff(): void
    {
        $this->orderCreated([['product' => 'test-widget', 'count' => 2]]);
        $this->handler(unavailableRate: 100)->handle(
            EventEnvelope::create(EventType::PAYMENT_ACCEPTED, self::ORDER, 'test'),
        );

        // Lost goods leave the stock; they are neither available nor reserved.
        self::assertSame([8, 0], $this->stock('test-widget'));
        self::assertSame('UNAVAILABLE', $this->reservationStatus());
        self::assertSame(
            [EventType::PRODUCTS_RESERVATION_CONFIRMED, EventType::PRODUCTS_RESERVATION_UNAVAILABLE],
            $this->emitted(),
        );

        // The OrderFailed that follows has nothing left to compensate.
        $this->receive(EventType::ORDER_FAILED);
        self::assertSame([8, 0], $this->stock('test-widget'));
        self::assertSame('UNAVAILABLE', $this->reservationStatus());
    }

    public function testAnEventThatCannotBeHandledYetCanBeRetried(): void
    {
        $payment = EventEnvelope::create(EventType::PAYMENT_ACCEPTED, self::ORDER, 'test');

        try {
            $this->handler()->handle($payment);
            self::fail('Shipping without a reservation must throw.');
        } catch (RuntimeException) {
        }

        // The event was not recorded as processed, so the retry takes effect.
        $this->orderCreated([['product' => 'test-widget', 'count' => 2]]);
        $this->handler()->handle($payment);

        self::assertSame('SHIPPED', $this->reservationStatus());
    }

    public function testGivingUpOnOrderCreatedReportsAFailedReservation(): void
    {
        $event = EventEnvelope::create(EventType::ORDER_CREATED, self::ORDER, 'test');
        $this->handler()->giveUp($event, new RuntimeException('database trouble'));

        self::assertSame('FAILED', $this->reservationStatus());
        self::assertSame([EventType::PRODUCTS_RESERVATION_FAILED], $this->emitted());
    }

    private function handler(?int $unavailableRate = null): SagaEventHandler
    {
        if ($unavailableRate === null) {
            return self::getContainer()->get(SagaEventHandler::class);
        }

        $c = self::getContainer();

        return new SagaEventHandler(
            $this->db,
            $c->get(\App\Infrastructure\ProcessedEvents::class),
            $c->get(\App\Reservation\ReservationRepository::class),
            $c->get(\App\Reservation\StockRepository::class),
            $c->get(Outbox::class),
            $c->get(\Psr\Log\LoggerInterface::class),
            $unavailableRate,
        );
    }

    private function receive(string $type, array $data = []): EventEnvelope
    {
        $event = EventEnvelope::create($type, self::ORDER, 'test', $data);
        $this->handler()->handle($event);

        return $event;
    }

    /** @param list<array{product: string, count: int}> $products */
    private function orderCreated(array $products): EventEnvelope
    {
        return $this->receive(EventType::ORDER_CREATED, ['products' => $products]);
    }

    /** @return array{int, int} available and reserved */
    private function stock(string $product): array
    {
        $row = $this->db->fetchNumeric('SELECT available, reserved FROM stock WHERE product = ?', [$product]);

        return [(int) $row[0], (int) $row[1]];
    }

    private function reservationStatus(): string
    {
        return $this->db->fetchOne('SELECT status FROM reservations WHERE order_id = ?', [self::ORDER]);
    }

    /** @return list<string> */
    private function emitted(): array
    {
        $events = self::getContainer()->get(Outbox::class)->pending(100);

        return array_values(array_map(static fn (EventEnvelope $event) => $event->eventType, $events));
    }
}
