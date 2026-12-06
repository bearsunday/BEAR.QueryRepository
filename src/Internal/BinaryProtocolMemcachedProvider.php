<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal;

use Memcached;
use Override;
use Ray\PsrCacheModule\MemcachedProvider;

/** @internal */
final class BinaryProtocolMemcachedProvider extends MemcachedProvider
{
    public function __construct(
        private readonly MemcachedProvider $provider,
    ) {
    }

    #[Override]
    public function get(): Memcached
    {
        $memcached = $this->provider->get();
        // TagAwareAdapter's tag version keys hold control characters, which the text protocol cannot read back,
        // so every tagged entry would miss.
        $memcached->setOption(Memcached::OPT_BINARY_PROTOCOL, true);

        return $memcached;
    }
}
