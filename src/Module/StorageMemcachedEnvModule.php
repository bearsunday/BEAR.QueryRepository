<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\QueryRepository\Internal\MemcachedServersProvider;
use BEAR\QueryRepository\Internal\StorageMemcachedPoolModule;
use Override;
use Ray\Di\AbstractModule;
use Ray\Di\EnvProvider;
use Ray\PsrCacheModule\Annotation\MemcacheConfig;

/**
 * Provides TagAwareAdapterInterface-ResourceObjectPool::class backed by Memcached, resolving the server list from an environment variable at runtime
 */
final class StorageMemcachedEnvModule extends AbstractModule
{
    /** @param string $serversEnv Environment variable name holding the server list (e.g. 'MEMCACHED_SERVERS' -> 'mem1.domain.com:11211:33,mem2.domain.com:11211:67') */
    public function __construct(
        private readonly string $serversEnv,
        AbstractModule|null $module = null,
    ) {
        parent::__construct($module);
    }

    #[Override]
    protected function configure(): void
    {
        $this->bind()->annotatedWith('memcachedServers')->toProvider(EnvProvider::class, $this->serversEnv);
        $this->bind()->annotatedWith(MemcacheConfig::class)->toProvider(MemcachedServersProvider::class);
        $this->install(new StorageMemcachedPoolModule());
    }
}
