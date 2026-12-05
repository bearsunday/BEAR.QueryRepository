<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\QueryRepository\Log\PoolErrorLogger;
use BEAR\RepositoryModule\Annotation\ResourceObjectPool;
use BEAR\RepositoryModule\Annotation\TagsPool;
use Memcached;
use Override;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Ray\Di\AbstractModule;
use Ray\Di\InjectionPoints;
use Ray\Di\Scope;
use Ray\PsrCacheModule\Annotation\CacheNamespace;
use Ray\PsrCacheModule\Annotation\Local;
use Ray\PsrCacheModule\Annotation\Shared;
use Ray\PsrCacheModule\ApcuAdapter;
use Ray\PsrCacheModule\MemcachedAdapter;
use Ray\PsrCacheModule\MemcachedProvider;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;

/**
 * Shared Memcached pool wiring installed by StorageMemcachedEnvModule and StorageMemcachedModule
 *
 * @internal
 */
final class StorageMemcachedPoolModule extends AbstractModule
{
    /**
     * The pool under the tag-aware adapter has a name of its own: `ProdQueryRepositoryModule` binds
     * `ResourceObjectPool` to the local cache, and a prod context applied over the app module wins.
     */
    private const string ITEMS_POOL = 'memcachedItemsPool';

    #[Override]
    protected function configure(): void
    {
        $this->bind(LoggerInterface::class)->annotatedWith('poolError')->to(PoolErrorLogger::class);
        $this->bind(MemcachedProvider::class)->annotatedWith(ResourceObjectPool::class)->to(BinaryProtocolMemcachedProvider::class);
        $this->bind(AdapterInterface::class)->annotatedWith(self::ITEMS_POOL)->toConstructor(
            MemcachedAdapter::class,
            [
                'provider' => ResourceObjectPool::class,
                'namespace' => CacheNamespace::class,
            ],
            // Memcached swallows backend failures the same way Redis does: without the cache log
            // in the adapter's hands, a store that is down is a run of ordinary misses.
            (new InjectionPoints())->addMethod('setLogger', 'poolError'),
        );
        $this->bind(CacheItemPoolInterface::class)->annotatedWith(Local::class)->toConstructor(ApcuAdapter::class, ['namespace' => CacheNamespace::class])->in(Scope::SINGLETON);
        $this->bind(CacheItemPoolInterface::class)->annotatedWith(Shared::class)->toConstructor(MemcachedAdapter::class, ['namespace' => CacheNamespace::class])->in(Scope::SINGLETON);
        $this->bind(Memcached::class)->toProvider(MemcachedProvider::class);
        $this->bind(MemcachedProvider::class);
        $this->bind(TagAwareAdapterInterface::class)->annotatedWith(ResourceObjectPool::class)->toConstructor(
            TagAwareAdapter::class,
            [
                'itemsPool' => self::ITEMS_POOL,
                'tagsPool' => TagsPool::class,
            ],
            (new InjectionPoints())->addMethod('setLogger', 'poolError'),
        );
    }
}
