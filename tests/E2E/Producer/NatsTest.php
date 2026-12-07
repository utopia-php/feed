<?php

declare(strict_types=1);

namespace Utopia\Feed\Tests\E2E\Producer;

use PHPUnit\Framework\Attributes\DataProvider;
use Utopia\CloudEvents\CloudEvent;
use Utopia\Feed\Appendable;
use Utopia\Feed\Exception\Invalid;
use Utopia\Feed\Exception\Transport;
use Utopia\Feed\Id;
use Utopia\Feed\Producer;
use Utopia\Feed\Store;
use Utopia\Feed\Store\Nats as NatsStore;
use Utopia\Feed\Tests\E2E\Support\UsesNats;
use Utopia\Feed\Tests\Producer\Base;
use Utopia\NATS\JetStream\JetStream;

class NatsTest extends Base
{
    use UsesNats;

    /** Trimming must happen on the server, not only in what read() returns. */
    public function testTheStreamItselfIsTrimmed(): void
    {
        $store = $this->store($this->name, maxSize: 10);
        $producer = new Producer($store, 'urn:test');

        foreach (\range(1, 30) as $i) {
            $producer->produce('event-' . $i);
        }

        $state = (new JetStream($this->nats()))->getStreamInfo('FEED_' . $this->name)->state;

        $this->assertSame(10, $state->messages);
        $this->assertSame(30, $state->lastSeq);
    }

    /**
     * A server can come up before any producer has created the stream. That
     * is an empty feed, not a failure, and reading must not create it.
     */
    public function testAFeedNobodyHasWrittenToIsEmpty(): void
    {
        $this->assertSame([], $this->store->read(null, 10));
        $this->assertSame([], $this->store->read('1796379902000-0', 10));
        $this->assertNull($this->store->tip());

        $this->assertNotContains('FEED_' . $this->name, (new JetStream($this->nats()))->getStreamNames(), 'Reading must not create the stream');
    }

    /**
     * A feed moved here from Redis keeps its consumers' positions: a Redis id
     * is a millisecond timestamp and a small sequence, so it reads from the
     * oldest retained event rather than past the end of the stream forever.
     */
    public function testAPositionFromAnotherBackendReadsWhatIsRetained(): void
    {
        $this->producer->produce('a');
        $this->producer->produce('b');

        $this->assertSame(['a', 'b'], \array_map(fn (CloudEvent $e): string => $e->type, $this->store->read('1796379902000-0', 10)));
    }

    /**
     * A Redis id's sequence is a per-millisecond counter, so it can land on a
     * sequence this stream used: it still reads everything retained.
     */
    public function testAPositionFromAnotherBackendOnAnExistingSequenceSkipsNothing(): void
    {
        $this->producer->produce('a');
        $this->producer->produce('b');
        $this->producer->produce('c');

        $types = fn (string $position): array => \array_map(fn (CloudEvent $e): string => $e->type, $this->store->read($position, 10));

        $this->assertSame(['a', 'b', 'c'], $types('1796379902000-1'));
        $this->assertSame(['a', 'b', 'c'], $types('1796379902000-3'), 'At the tip, too');
    }

    /** A foreign position past the end reads what is retained instead of waiting for the stream to pass it. */
    public function testAPositionFromAnotherBackendPastTheEndReadsWhatIsRetained(): void
    {
        $this->producer->produce('a');

        $this->assertSame(['a'], \array_map(fn (CloudEvent $e): string => $e->type, $this->store->read('1796379902000-5', 10)));
    }

    /** The stream's own positions still read from the event after them, at the tip included. */
    public function testItsOwnPositionsReadOnFromThere(): void
    {
        $types = fn (string $position): array => \array_map(fn (CloudEvent $e): string => $e->type, $this->store->read($position, 10));

        $this->producer->produce('a');
        $b = $this->producer->produce('b');

        $this->assertSame([], $types($b));

        $this->producer->produce('c');

        $this->assertSame(['c'], $types($b));
    }

    /** A position from before the stream was recreated reads the new stream from its start. */
    public function testAPositionFromADeletedStreamReadsTheNewOne(): void
    {
        $this->producer->produce('a');
        $this->producer->produce('b');
        $old = $this->producer->produce('c');

        (new JetStream($this->nats()))->deleteStream('FEED_' . $this->name);

        $this->producer->produce('d');
        $this->producer->produce('e');

        $this->assertSame(['d', 'e'], \array_map(fn (CloudEvent $e): string => $e->type, $this->store->read($old, 10)));
    }

    public function testAPositionIsTheProducersClockAndTheStreamSequence(): void
    {
        $before = (int) \floor(\microtime(true) * 1000);
        $id = $this->producer->produce('a');
        $after = (int) \ceil(\microtime(true) * 1000);

        [$timestamp, $sequence] = Id::decode($id);

        $this->assertGreaterThanOrEqual($before, $timestamp);
        $this->assertLessThanOrEqual($after, $timestamp);
        $this->assertSame(1, $sequence);
    }

    /** A deleted stream is recreated by the next append instead of failing every one after it. */
    public function testAppendingRecreatesAStreamDeletedUnderneathIt(): void
    {
        $this->producer->produce('a');

        (new JetStream($this->nats()))->deleteStream('FEED_' . $this->name);

        $this->producer->produce('b');

        $this->assertSame(['b'], \array_map(fn (CloudEvent $e): string => $e->type, $this->store->read(null, 10)));
    }

    /** Stream names and subject tokens refuse `.`, `*`, `>` and whitespace. */
    #[DataProvider('unusableNames')]
    public function testRejectsANameThatCannotBeAStream(string $name): void
    {
        $this->expectException(Invalid::class);

        new NatsStore($this->nats(), $name);
    }

    /** @return array<string, array{string}> */
    public static function unusableNames(): array
    {
        return [
            'dot' => ['edge.v2'],
            'wildcard' => ['edge*'],
            'tail wildcard' => ['edge>'],
            'space' => ['edge feed'],
            'colon' => ['edge:v2'],
        ];
    }

    /**
     * @param callable(Store&Appendable): void $operation
     */
    #[DataProvider('operations')]
    public function testABackendThatCannotBeReachedRaisesTransport(callable $operation): void
    {
        $store = new NatsStore(self::closedNats(), $this->name);

        $this->expectException(Transport::class);

        $operation($store);
    }

    /**
     * @return array<string, array{callable(Store&Appendable): void}>
     */
    public static function operations(): array
    {
        return [
            'read' => [static function (Store&Appendable $store): void {
                $store->read(null, 10);
            }],
            'tip' => [static function (Store&Appendable $store): void {
                $store->tip();
            }],
            'append' => [static function (Store&Appendable $store): void {
                $store->append(new CloudEvent(id: '', type: 'test', source: 'urn:test'));
            }],
        ];
    }
}
