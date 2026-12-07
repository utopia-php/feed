<?php

declare(strict_types=1);

namespace Utopia\Feed\Store;

use Utopia\CloudEvents\CloudEvent;
use Utopia\Feed\Appendable;
use Utopia\Feed\Store;
use Utopia\NATS\Connection;
use Utopia\NATS\JetStream\StorageType;
use Utopia\Pools\Pool as UtopiaPool;

/**
 * {@see Nats} over a pool of connections, so concurrent coroutines never share
 * one socket. Each call checks a connection out for exactly as long as it
 * takes.
 */
class NatsPool extends Store implements Appendable
{
    /**
     * @param UtopiaPool<Connection> $pool
     */
    public function __construct(
        protected readonly UtopiaPool $pool,
        string $name,
        int $maxSize = self::MAX_SIZE,
        int $pollInterval = self::POLL_INTERVAL,
        protected readonly int $replicas = 1,
        protected readonly ?float $maxAge = null,
        protected readonly StorageType $storage = StorageType::File,
    ) {
        parent::__construct($name, $maxSize, $pollInterval);

        // Now rather than on the first checkout.
        Nats::validate($name, $replicas, $maxAge);
    }

    private function inner(Connection $connection): Nats
    {
        return new Nats($connection, $this->name, $this->maxSize, $this->pollInterval, $this->replicas, $this->maxAge, $this->storage);
    }

    public function append(CloudEvent $event): string
    {
        return $this->pool->use(
            fn (Connection $connection): string => $this->inner($connection)->append($event)
        );
    }

    public function tip(): ?string
    {
        return $this->pool->use(
            fn (Connection $connection): ?string => $this->inner($connection)->tip()
        );
    }

    public function read(?string $lastEventId, int $limit): array
    {
        return $this->pool->use(
            fn (Connection $connection): array => $this->inner($connection)->read($lastEventId, $limit)
        );
    }
}
