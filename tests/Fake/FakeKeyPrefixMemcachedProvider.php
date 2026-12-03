<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use Memcached;
use Override;
use Ray\PsrCacheModule\MemcachedProvider;

final class FakeKeyPrefixMemcachedProvider extends MemcachedProvider
{
    public const KEY_PREFIX = 'app_';

    #[Override]
    public function get(): Memcached
    {
        $memcached = parent::get();
        $memcached->setOption(Memcached::OPT_PREFIX_KEY, self::KEY_PREFIX);

        return $memcached;
    }
}
