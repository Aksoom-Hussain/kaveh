<?php

declare(strict_types=1);

namespace Kaveh\Tests;

use Kaveh\Contracts\EventEnvelope;
use Kaveh\Contracts\EventType;
use PHPUnit\Framework\TestCase;

final class EventEnvelopeTest extends TestCase
{
    public function test_round_trip(): void
    {
        $event = EventEnvelope::fromArray([
            'type' => 'custom',
            'name' => 'checkout.failed',
            'level' => 'error',
            'tags' => ['billing'],
            'context' => ['order_id' => 1],
        ]);

        $this->assertSame(EventType::Custom, $event->type);
        $this->assertSame('checkout.failed', $event->name);
        $this->assertSame('custom', $event->toArray()['type']);
    }

    public function test_validate(): void
    {
        $this->assertNotEmpty(EventEnvelope::validate([]));
        $this->assertSame([], EventEnvelope::validate([
            'type' => 'exception',
            'name' => 'RuntimeException',
        ]));
        $this->assertSame([], EventEnvelope::validate([
            'type' => 'system',
            'name' => 'system.stats',
            'context' => ['cpu_percent' => 12.5],
        ]));
        $this->assertNotEmpty(EventEnvelope::validate([
            'type' => 'request',
            'name' => str_repeat('a', EventEnvelope::MAX_NAME_LENGTH + 1),
        ]));
        $this->assertNotEmpty(EventEnvelope::validate([
            'type' => 'system',
            'name' => 'system.stats',
            'hostname' => str_repeat('h', EventEnvelope::MAX_HOSTNAME_LENGTH + 1),
        ]));
    }
}
