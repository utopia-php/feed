<?php

declare(strict_types=1);

namespace Utopia\Feed\Tests\E2E\Consumer;

use Utopia\CloudEvents\CloudEvent;
use Utopia\Feed\Producer;
use Utopia\Feed\Tests\Consumer\Base;
use Utopia\Feed\Tests\E2E\Support\UsesNats;

class NatsTest extends Base
{
    use UsesNats;

    /**
     * The shared scenarios consume a memory feed, so the paging arithmetic is
     * otherwise never run against sequences JetStream assigns.
     */
    public function testPagesAStreamInBatchesWithoutSkippingOrRepeating(): void
    {
        $store = $this->store($this->name);
        $producer = new Producer($store, 'urn:test');

        foreach (\range(1, 10) as $i) {
            $producer->produce('event-' . $i);
        }

        $consumer = $this->consumer(batch: 3, store: $store);

        $seen = [];
        foreach (\range(1, 4) as $ignored) {
            $seen = [...$seen, ...$this->drain($consumer)];
        }

        $this->assertSame(\array_map(static fn (int $i): string => 'event-' . $i, \range(1, 10)), $seen);
        $this->assertSame(0, $consumer->consume(fn (CloudEvent $event) => null), 'And then it is caught up');
    }
}
