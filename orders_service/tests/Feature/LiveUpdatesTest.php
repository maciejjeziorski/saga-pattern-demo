<?php

namespace Tests\Feature;

use App\Listeners\SendOpenOrders;
use App\Enums\OrderStatus;
use App\Models\Order;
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

    private function make(): Order
    {
        return Order::create([
            'status' => OrderStatus::Created,
            'customer_name' => 'Jane',
            'customer_email' => 'jane@example.com',
            'products' => [],
            'delivery_price_cents' => 0,
            'total_price_cents' => 100,
        ]);
    }

    public function testItAnnouncesANewRecordAndAChangedStatusOnly(): void
    {
        Event::fake([AnonymousEvent::class]);

        $order = $this->make();
        Event::assertDispatchedTimes(AnonymousEvent::class, 1);

        $order->touch();
        Event::assertDispatchedTimes(AnonymousEvent::class, 1);

        $order->update(['status' => OrderStatus::Pending]);
        Event::assertDispatchedTimes(AnonymousEvent::class, 2);
        Event::assertDispatched(
            AnonymousEvent::class,
            fn (AnonymousEvent $event) => $event->broadcastAs() === 'changed'
                && (string) $event->broadcastOn()[0] === 'orders'
                && $event->broadcastWith()['record']['order_id'] === $order->id
                && $event->broadcastWith()['record']['status'] === 'PENDING'
                && $event->broadcastWith()['total'] === 1,
        );
    }

    public function testASubscriberReceivesTheOpenOrders(): void
    {
        $order = $this->make();
        $connection = new RecordingConnection();

        $subscribe = ['event' => 'pusher:subscribe', 'data' => ['channel' => 'orders']];
        (new SendOpenOrders())->handle(new MessageReceived($connection, (string) json_encode($subscribe)));
        (new SendOpenOrders())->handle(new MessageReceived($connection, '{"event":"pusher:pong"}'));

        $this->assertCount(1, $connection->sent);
        $sent = json_decode($connection->sent[0], true);
        $this->assertSame('snapshot', $sent['event']);
        $data = json_decode($sent['data'], true);
        $this->assertSame(1, $data['total']);
        $this->assertSame($order->id, $data['records'][0]['order_id']);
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

        $order = $this->make();

        $this->assertModelExists($order);
    }
}
