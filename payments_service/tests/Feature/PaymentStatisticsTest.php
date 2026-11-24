<?php

namespace Tests\Feature;

use App\Enums\PaymentStatus;
use App\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;

class PaymentStatisticsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake();
    }

    private function payment(PaymentStatus $status, int $daysAgo = 0): Payment
    {
        return Payment::forceCreate([
            'order_id' => (string) Str::uuid(),
            'amount_cents' => 1050,
            'status' => $status,
            'created_at' => now()->subDays($daysAgo),
        ]);
    }

    private function attempt(Payment $payment, bool $success): void
    {
        $payment->attempts()->create([
            'success' => $success,
            'payment_method' => 'card',
            'attempted_at' => now()->toIso8601String(),
        ]);
    }

    public function testItSummarisesPaymentsAndAttempts(): void
    {
        $paid = $this->payment(PaymentStatus::Paid);
        $this->attempt($paid, false);
        $this->attempt($paid, true);
        $this->payment(PaymentStatus::Refunded);
        $this->attempt($this->payment(PaymentStatus::Paid, 3), true);

        $this->getJson('/payments/stats')
            ->assertOk()
            ->assertJsonPath('payments.total', 3)
            ->assertJsonPath('payments.by_status.PAID', 2)
            ->assertJsonPath('payments.by_status.CANCELED', 0)
            ->assertJsonPath('amounts.collected', 21)
            ->assertJsonPath('amounts.refunded', 10.5)
            ->assertJsonPath('attempts.total', 3)
            ->assertJsonPath('attempts.acceptance_rate', 66.7)
            ->assertJsonPath('attempts.by_method.0', ['method' => 'card', 'accepted' => 2, 'rejected' => 1]);

        $this->getJson('/payments/stats?period=24h')
            ->assertJsonPath('payments.total', 2)
            ->assertJsonPath('attempts.total', 2);
    }

    public function testItIsEmptyWithoutPayments(): void
    {
        $this->getJson('/payments/stats')
            ->assertOk()
            ->assertJsonPath('payments.total', 0)
            ->assertJsonPath('attempts.acceptance_rate', null);
    }

    public function testItRejectsAnUnknownPeriod(): void
    {
        $this->getJson('/payments/stats?period=2y')->assertUnprocessable();
    }
}
