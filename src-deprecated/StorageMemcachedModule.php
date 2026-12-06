<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\QueryRepository\Internal\MemcachedServersProvider;
use BEAR\QueryRepository\Internal\StorageMemcachedPoolModule;
use Override;
use Ray\Di\AbstractModule;
use Ray\PsrCacheModule\Annotation\MemcacheConfig;

/**
 * Provides TagAwareAdapterInterface-ResourceObjectPool::class backed by Memcached
 *
 * @deprecated Use StorageMemcachedEnvModule so server addresses are read from the environment at runtime instead of being compiled into DI bindings.
 */
final class StorageMemcachedModule extends AbstractModule
{
    /** @param string $servers 'mem1.domain.com:11211:33,mem2.domain.com:11211:67' {host}:{port}:{weight} */
    public function __construct(
        private readonly string $servers,
        AbstractModule|null $module = null,
    ) {
        parent::__construct($module);
    }

    /** {@inheritDoc} */
    #[Override]
    protected function configure(): void
    {
        $this->bind()->annotatedWith('memcachedServers')->toInstance($this->servers);
        $this->bind()->annotatedWith(MemcacheConfig::class)->toProvider(MemcachedServersProvider::class);
        $this->install(new StorageMemcachedPoolModule());
    }
}
