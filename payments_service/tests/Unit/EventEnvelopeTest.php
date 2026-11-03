<?php

namespace Tests\Unit;

use App\Messaging\EventEnvelope;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class EventEnvelopeTest extends TestCase
{
    public function test_it_survives_a_round_trip_including_the_trace_context(): void
    {
        $traceparent = '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01';
        $event = EventEnvelope::create('OrderCreated', 'order-1', 'test', ['total_price' => 10.0])->withTraceparent($traceparent);

        $copy = EventEnvelope::fromJson($event->toJson());

        $this->assertEquals($event, $copy);
        $this->assertSame($traceparent, $copy->traceparent);
    }

    public function test_the_trace_context_is_optional(): void
    {
        $event = EventEnvelope::create('OrderCreated', 'order-1', 'test');

        $this->assertStringNotContainsString('traceparent', $event->toJson());
        $this->assertNull(EventEnvelope::fromJson($event->toJson())->traceparent);
    }

    public function test_it_rejects_a_message_without_the_required_fields(): void
    {
        $this->expectException(InvalidArgumentException::class);

        EventEnvelope::fromJson('{"event_type":"OrderCreated"}');
    }
}
