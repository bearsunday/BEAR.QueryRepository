<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal;

use Override;
use Ray\Di\Di\Named;
use Ray\Di\ProviderInterface;

use function array_map;
use function explode;

/**
 * Parses a Memcached server list resolved by EnvProvider into the tuple list expected by MemcachedProvider
 *
 * @implements ProviderInterface<list<list<string>>>
 * @internal
 */
final readonly class MemcachedServersProvider implements ProviderInterface
{
    public function __construct(
        #[Named('memcachedServers')]
        private string $servers,
    ) {
    }

    /** @return list<list<string>> */
    #[Override]
    public function get(): array
    {
        return array_map(
            static fn (string $server): array => explode(':', $server),
            explode(',', $this->servers),
        );
    }
}
