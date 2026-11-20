<?php

namespace Tests\Feature;

use App\Listeners\SendOpenPayments;
use App\Enums\PaymentStatus;
use App\Models\Payment;
use Illuminate\Broadcasting\AnonymousEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Reverb\Events\MessageReceived;
use RuntimeException;
use Tests\RecordingConnection;
use Tests\TestCase;

class LiveUpdatesTest extends TestCase
{
    use RefreshDatabase;

    private function make(): Payment
    {
        return Payment::create([
            'order_id' => '9b7e6f0a-0000-4000-8000-000000000001',
            'amount_cents' => 100,
            'status' => PaymentStatus::Created,
        ]);
    }

    public function testItAnnouncesANewRecordAndAChangedStatusOnly(): void
    {
        Event::fake([AnonymousEvent::class]);

        $payment = $this->make();
        Event::assertDispatchedTimes(AnonymousEvent::class, 1);

        $payment->touch();
        Event::assertDispatchedTimes(AnonymousEvent::class, 1);

        $payment->update(['status' => PaymentStatus::Pending]);
        Event::assertDispatchedTimes(AnonymousEvent::class, 2);
        Event::assertDispatched(
            AnonymousEvent::class,
            fn (AnonymousEvent $event) => $event->broadcastAs() === 'changed'
                && (string) $event->broadcastOn()[0] === 'payments'
                && $event->broadcastWith()['record']['payment_id'] === $payment->id
                && $event->broadcastWith()['record']['status'] === 'PENDING'
                && $event->broadcastWith()['total'] === 1,
        );
    }

    public function testASubscriberReceivesTheOpenPayments(): void
    {
        $payment = $this->make();
        $connection = new RecordingConnection();

        $subscribe = ['event' => 'pusher:subscribe', 'data' => ['channel' => 'payments']];
        (new SendOpenPayments())->handle(new MessageReceived($connection, (string) json_encode($subscribe)));
        (new SendOpenPayments())->handle(new MessageReceived($connection, '{"event":"pusher:pong"}'));

        $this->assertCount(1, $connection->sent);
        $sent = json_decode($connection->sent[0], true);
        $this->assertSame('snapshot', $sent['event']);
        $data = json_decode($sent['data'], true);
        $this->assertSame(1, $data['total']);
        $this->assertSame($payment->id, $data['records'][0]['payment_id']);
    }

    public function testNothingIsAnnouncedWhenTheTransactionRollsBack(): void
    {
        Event::fake([AnonymousEvent::class]);

        try {
            DB::transaction(function (): void {
                $this->make();

                throw new RuntimeException('Roll back');
            });
        } catch (RuntimeException) {
        }

        Event::assertNotDispatched(AnonymousEvent::class);
    }

    public function testAnUnreachableWebSocketServerDoesNotBreakTheChange(): void
    {
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'key',
            'broadcasting.connections.reverb.secret' => 'secret',
            'broadcasting.connections.reverb.app_id' => 'app',
            'broadcasting.connections.reverb.options.host' => '127.0.0.1',
            'broadcasting.connections.reverb.options.port' => 1,
        ]);

        $payment = $this->make();

        $this->assertModelExists($payment);
    }
}
