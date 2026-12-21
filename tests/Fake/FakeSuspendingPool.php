<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use Override;
use Psr\Cache\CacheItemInterface;
use Swoole\Coroutine;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\CacheItem;

/**
 * A pool that hands control to another coroutine at each round trip, as a network store does in a coroutine server
 *
 * Only a coroutine whose context has this class name set yields; whoever set it resumes the coroutine.
 */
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
        if ((Coroutine::getContext()[self::class] ?? false) === true) {
            Coroutine::yield();
        }
    }
}
