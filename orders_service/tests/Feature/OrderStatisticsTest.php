<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class OrderStatisticsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake();
        Carbon::setTestNow('2026-12-05 12:30:00');
    }

    /** @param array<string, mixed> $attributes */
    private function order(OrderStatus $status, int $minutesAgo, array $attributes = []): void
    {
        $at = now()->subMinutes($minutesAgo);

        Order::forceCreate($attributes + [
            'status' => $status,
            'customer_name' => 'Jane',
            'customer_email' => 'jane@example.com',
            'products' => [['product' => 'mouse', 'count' => 2, 'unit_price' => 10.25]],
            'delivery_price_cents' => 0,
            'total_price_cents' => 2050,
            'created_at' => $at,
            'updated_at' => $at,
        ]);
    }

    public function testItIsEmptyWithoutOrders(): void
    {
        $this->getJson('/orders/stats')
            ->assertOk()
            ->assertJsonPath('totals.orders', 0)
            ->assertJsonPath('success_rate', null)
            ->assertJsonPath('amounts.average_completed', null)
            ->assertJsonPath('durations.to_paid', null)
            ->assertJsonPath('failures', [])
            ->assertJsonPath('products.items', [])
            ->assertJsonPath('timeline.buckets', []);
    }

    public function testItSummarisesTheOrders(): void
    {
        $this->order(OrderStatus::Paid, 10, [
            'pending_at' => now()->subMinutes(10)->addSeconds(3),
            'last_payment_at' => now()->subMinutes(10)->addSeconds(8)->toIso8601String(),
        ]);
        $this->order(OrderStatus::Failed, 20, ['failure_reason' => 'PaymentFailed: too much']);
        $this->order(OrderStatus::Failed, 20, ['failure_reason' => 'Timeout: the payment was not made in time']);
        $this->order(OrderStatus::Failed, 20, ['failure_reason' => 'Timeout: the payment was not made in time']);
        $this->order(OrderStatus::Pending, 1);

        $this->getJson('/orders/stats')
            ->assertOk()
            ->assertJsonPath('totals', [
                'orders' => 5, 'created' => 0, 'pending' => 1, 'completed' => 1, 'failed' => 3,
            ])
            ->assertJsonPath('success_rate', 25)
            ->assertJsonPath('amounts.completed', 20.5)
            ->assertJsonPath('amounts.failed', 61.5)
            ->assertJsonPath('amounts.average_completed', 20.5)
            ->assertJsonPath('durations.to_payable', ['median' => 3, 'p95' => 3])
            ->assertJsonPath('durations.to_paid', ['median' => 8, 'p95' => 8])
            ->assertJsonPath('failures', [
                ['cause' => 'payment_timeout', 'count' => 2],
                ['cause' => 'payment_failed', 'count' => 1],
            ])
            ->assertJsonPath('products.items.0', ['product' => 'mouse', 'orders' => 5, 'units' => 10, 'value' => 102.5])
            ->assertJsonPath('timeline.unit', 'day')
            ->assertJsonPath('timeline.buckets.0.completed', 1)
            ->assertJsonPath('timeline.buckets.0.failed', 3)
            ->assertJsonPath('timeline.buckets.0.in_progress', 1);
    }

    public function testItRecognisesFailureReasonsWithTheOldAndTheNewEventNames(): void
    {
        $this->order(OrderStatus::Failed, 5, ['failure_reason' => 'ReservationFailed: none left']);
        $this->order(OrderStatus::Failed, 5, ['failure_reason' => 'ProductsReservationFailed: none left']);

        $this->getJson('/orders/stats')->assertJsonPath('failures', [['cause' => 'reservation_failed', 'count' => 2]]);
    }

    public function testItKeepsToThePeriodAndCanExcludeLoadTests(): void
    {
        $this->order(OrderStatus::Paid, 5);
        $this->order(OrderStatus::Paid, 5, ['customer_email' => 'load@example.com']);
        $this->order(OrderStatus::Paid, 120);

        $this->getJson('/orders/stats?period=1h')
            ->assertJsonPath('totals.orders', 2)
            ->assertJsonPath('timeline.unit', 'minute')
            ->assertJsonCount(60, 'timeline.buckets')
            ->assertJsonPath('timeline.buckets.54.completed', 2);

        $this->getJson('/orders/stats?period=24h&exclude_load_tests=1')
            ->assertJsonPath('totals.orders', 2)
            ->assertJsonCount(24, 'timeline.buckets');
    }

    public function testItRejectsAnUnknownPeriod(): void
    {
        $this->getJson('/orders/stats?period=2y')->assertUnprocessable();
    }
}
