<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\RepositoryModule\Annotation\ResourceObjectPool;
use Override;
use Psr\Cache\CacheItemInterface;
use Ray\Di\Di\Named;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\CacheItem;

/**
 * A tags pool that saves every tag version with a lifetime, so a `volatile-*` Redis can evict it
 *
 * @internal
 */
final readonly class ExpiringTags implements AdapterInterface
{
    public function __construct(
        #[ResourceObjectPool]
        private AdapterInterface $pool,
        #[Named('tagLifetime')]
        private int $lifetime,
    ) {
    }

    #[Override]
    public function getItem(mixed $key): CacheItem
    {
        return $this->pool->getItem($key);
    }

    /**
     * {@inheritDoc}
     *
     * @return iterable<string, CacheItem>
     */
    #[Override]
    public function getItems(array $keys = []): iterable
    {
        return $this->pool->getItems($keys);
    }

    #[Override]
    public function clear(string $prefix = ''): bool
    {
        return $this->pool->clear($prefix);
    }

    #[Override]
    public function hasItem(mixed $key): bool
    {
        return $this->pool->hasItem($key);
    }

    #[Override]
    public function deleteItem(mixed $key): bool
    {
        return $this->pool->deleteItem($key);
    }

    /** {@inheritDoc} */
    #[Override]
    public function deleteItems(array $keys): bool
    {
        return $this->pool->deleteItems($keys);
    }

    #[Override]
    public function save(CacheItemInterface $item): bool
    {
        return $this->pool->save($item->expiresAfter($this->lifetime));
    }

    #[Override]
    public function saveDeferred(CacheItemInterface $item): bool
    {
        return $this->pool->saveDeferred($item->expiresAfter($this->lifetime));
    }

    #[Override]
    public function commit(): bool
    {
        return $this->pool->commit();
    }
}
