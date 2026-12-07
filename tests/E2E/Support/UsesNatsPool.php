<?php

declare(strict_types=1);

namespace Utopia\Feed\Tests\E2E\Support;

use Utopia\Feed\Appendable;
use Utopia\Feed\Store;
use Utopia\Feed\Store\NatsPool;
use Utopia\NATS\Connection;
use Utopia\Pools\Adapter\Stack;
use Utopia\Pools\Pool as UtopiaPool;

/**
 * The pooled NATS store: the same server the plain adapter talks to, with a
 * connection borrowed per operation.
 */
trait UsesNatsPool
{
    use UsesNats;

    /** @var UtopiaPool<Connection>|null */
    private ?UtopiaPool $pool = null;

    /** @return UtopiaPool<Connection> */
    protected function pool(): UtopiaPool
    {
        /** @var UtopiaPool<Connection> $pool */
        $pool = $this->pool ??= new UtopiaPool(new Stack(), 'feed-tests', 4, static fn (): Connection => Connection::connect(self::natsUrl()), 3.0);

        return $pool;
    }

    protected function store(string $name, int $maxSize = 100_000, int $pollInterval = 500): Store&Appendable
    {
        return new NatsPool($this->pool(), $name, $maxSize, $pollInterval);
    }
}
