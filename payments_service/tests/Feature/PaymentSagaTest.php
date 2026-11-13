<?php

namespace Tests\Feature;

use App\Enums\PaymentMethod;
use App\Messaging\EventEnvelope;
use App\Messaging\EventType;
use App\Messaging\Outbox;
use App\Models\Payment;
use App\Services\PaymentGateway;
use App\Services\SagaEventHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PaymentSagaTest extends TestCase
{
    use RefreshDatabase;

    private const ORDER = '9b7e6f0a-0000-4000-8000-0000000000aa';

    private function receive(string $type, array $data = []): void
    {
        app(SagaEventHandler::class)->handle(EventEnvelope::create($type, self::ORDER, 'test', $data));
    }

    /** @return list<string> */
    private function emitted(): array
    {
        return array_values(array_map(fn (EventEnvelope $e) => $e->eventType, app(Outbox::class)->pending(100)));
    }

    private function gateway(?string ...$results): void
    {
        $this->app->instance(PaymentGateway::class, new class ($results) implements PaymentGateway {
            public function __construct(private array $results)
            {
            }

            public function charge(int $amountCents, PaymentMethod $method): ?string
            {
                return array_shift($this->results);
            }
        });
    }

    private function pay(float $amount = 49.98)
    {
        return $this->postJson(
            '/payments/' . Payment::sole()->id . '/pay',
            ['amount' => $amount, 'payment_method' => 'card'],
        );
    }

    public function testAPaymentCanBeRetriedAfterARejectionButNotMadeTwice(): void
    {
        $this->gateway('declined', null);
        $this->receive(EventType::ORDER_CREATED, ['total_price' => 49.98]);

        $this->pay()->assertConflict(); // the order is not PENDING yet
        $this->receive(EventType::ORDER_PENDING);
        $this->pay(1)->assertUnprocessable()->assertJsonValidationErrors('amount');

        $this->pay()->assertStatus(402)->assertJsonPath('success', false)->assertJsonPath('status', 'PENDING');
        $this->pay()->assertOk()->assertJsonPath('status', 'PAID');
        $this->pay()->assertConflict();

        $this->assertSame(
            [EventType::PAYMENT_CREATED, EventType::PAYMENT_REJECTED, EventType::PAYMENT_ACCEPTED],
            $this->emitted(),
        );
    }

    public function testOrderFailedCancelsThePayment(): void
    {
        $this->receive(EventType::ORDER_CREATED, ['total_price' => 49.98]);
        $this->receive(EventType::ORDER_FAILED);

        $this->pay()->assertConflict();
        $this->assertSame([EventType::PAYMENT_CREATED, EventType::PAYMENT_CANCELED], $this->emitted());
    }

    public function testOrderFailedAfterAPaymentRefundsItOnce(): void
    {
        $this->gateway(null);
        $this->receive(EventType::ORDER_CREATED, ['total_price' => 49.98]);
        $this->receive(EventType::ORDER_PENDING);
        $this->pay()->assertOk();

        $this->receive(EventType::ORDER_FAILED, ['reason' => 'broken']);
        $this->receive(EventType::ORDER_FAILED, ['reason' => 'broken']);

        $this->assertSame('REFUNDED', Payment::sole()->status->value);
        $this->pay()->assertConflict();
        $this->assertSame(
            [EventType::PAYMENT_CREATED, EventType::PAYMENT_ACCEPTED, EventType::PAYMENT_REFUNDED],
            $this->emitted(),
        );
    }

    public function testTheListShowsOnlyPaymentsInProgress(): void
    {
        $this->gateway(null);
        $this->receive(EventType::ORDER_CREATED, ['total_price' => 49.98]);
        $this->getJson('/payments')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.status', 'CREATED');

        $this->receive(EventType::ORDER_PENDING);
        $this->getJson('/payments')->assertJsonPath('data.0.status', 'PENDING');
        $this->getJson('/payments?limit=1')->assertJsonCount(1, 'data')->assertJsonPath('total', 1);

        $this->pay()->assertOk();
        $this->getJson('/payments')->assertJsonCount(0, 'data');
    }

    public function testOrderFailedArrivingFirstPreventsAPayment(): void
    {
        $this->receive(EventType::ORDER_FAILED);
        $this->receive(EventType::ORDER_CREATED, ['total_price' => 49.98]);

        $this->assertSame('CANCELED', Payment::sole()->status->value);
        $this->assertSame([], $this->emitted());
    }
}
