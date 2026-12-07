<?php

declare(strict_types=1);

namespace Utopia\Feed\Tests\E2E\Support;

use Utopia\Feed\Appendable;
use Utopia\Feed\Cursor;
use Utopia\Feed\Cursor\Memory as MemoryCursor;
use Utopia\Feed\Store;
use Utopia\Feed\Store\Nats as NatsStore;
use Utopia\NATS\Connection;
use Utopia\NATS\Exception\NatsException;
use Utopia\NATS\JetStream\JetStream;

/**
 * The NATS store, against the real JetStream server the suite's container
 * links to. Feed names are unique per test (the base classes see to that),
 * so each test gets its own stream, deleted on the way out.
 *
 * NATS has no cursor adapter: a consumer keeps its position wherever it
 * likes, so the memory one stands in.
 */
trait UsesNats
{
    private ?Connection $nats = null;

    protected static function natsUrl(): string
    {
        return 'nats://' . (\getenv('NATS_HOST') ?: 'nats') . ':' . (\getenv('NATS_PORT') ?: '4222');
    }

    protected function nats(): Connection
    {
        return $this->nats ??= Connection::connect(self::natsUrl());
    }

    /**
     * A connection that has been closed: every call on it fails inside the
     * client, the way a dropped server would.
     */
    protected static function closedNats(): Connection
    {
        $connection = Connection::connect(self::natsUrl());
        $connection->close();

        return $connection;
    }

    protected function store(string $name, int $maxSize = 100_000, int $pollInterval = 500): Store&Appendable
    {
        return new NatsStore($this->nats(), $name, $maxSize, $pollInterval);
    }

    protected function cursor(): Cursor
    {
        return new MemoryCursor();
    }

    protected function tearDown(): void
    {
        $js = new JetStream($this->nats());

        foreach ($js->getStreamNames() as $stream) {
            if (\str_starts_with($stream, 'FEED_' . $this->name)) {
                try {
                    $js->deleteStream($stream);
                } catch (NatsException) {
                    // Already gone.
                }
            }
        }

        $this->nats()->close();
        $this->nats = null;
    }
}
