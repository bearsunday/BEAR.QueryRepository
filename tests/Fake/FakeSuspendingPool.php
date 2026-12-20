<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use Fiber;
use Override;
use Psr\Cache\CacheItemInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\CacheItem;

/** A pool that hands control to another fiber at each round trip, as a network store does in a coroutine server */
final class FakeSuspendingPool extends ArrayAdapter
{
    #[Override]
    public function getItem(mixed $key): CacheItem
    {
        $this->suspend();

        return parent::getItem($key);
    }

    /** @inheritDoc */
    #[Override]
    public function getItems(array $keys = []): iterable
    {
        $this->suspend();

        return parent::getItems($keys);
    }

    #[Override]
    public function save(CacheItemInterface $item): bool
    {
        $this->suspend();

        return parent::save($item);
    }

    private function suspend(): void
    {
        if (Fiber::getCurrent() instanceof Fiber) {
            Fiber::suspend();
        }
    }
}
