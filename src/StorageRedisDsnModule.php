<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\QueryRepository\Log\PoolErrorLogger;
use BEAR\RepositoryModule\Annotation\MarshallerOptions;
use BEAR\RepositoryModule\Annotation\RedisDsn;
use BEAR\RepositoryModule\Annotation\RedisDsnOptions;
use BEAR\RepositoryModule\Annotation\ResourceObjectPool;
use Override;
use Psr\Log\LoggerInterface;
use Ray\Di\AbstractModule;
use Ray\Di\InjectionPoints;
use Ray\Di\ProviderInterface;
use Ray\Di\Scope;
use Ray\PsrCacheModule\Annotation\CacheNamespace;
use ReflectionException;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;
use Symfony\Component\Cache\Marshaller\MarshallerInterface;

/**
 * Provides TagAwareAdapterInterface-ResourceObjectPool::class backed by Redis
 */
final class StorageRedisDsnModule extends AbstractModule
{
    /**
     * Every key carries a TTL: a `volatile-*` Redis evicts only those, and one without `maxmemory` frees memory only by expiry.
     * A tag that expires before its entries makes them misses.
     */
    private const int UNSET_LIFETIME = 8_640_000;
    private const int TAG_LIFETIME = 31_536_000;

    /**
     * The pools under the tag-aware adapter have names of their own: `ProdQueryRepositoryModule` binds
     * `ResourceObjectPool` to the local cache, and a prod context applied over the app module wins.
     */
    private const string ITEMS_POOL = 'redisItemsPool';
    private const string TAGS_POOL = 'redisTagsPool';

    /**
     * Redis configuration DSN
     *
     * @param string                                                   $dsn                Redis DSN
     * @param array<string, bool|int|string|array<string, mixed>|null> $options            Redis DSN Options
     * @param int                                                      $defaultLifetime    Lifetime in seconds of an entry saved without one; 0 keeps it 8640000 seconds (100 days)
     * @param array<string, mixed>                                     $marshallingOptions Marshalling options
     *
     * Empty $marshallingOptions compress values with deflate. Given options are used as they are, so a marshaller is
     * set only with `'enabled' => true`:
     * <code>
     * new StorageRedisDsnModule('redis://localhost:6379', marshallingOptions: ['enabled' => false]); // uncompressed
     * new StorageRedisDsnModule(
     *     dsn: 'redis://localhost:6379',
     *     marshallingOptions: [
     *         'enabled' => true,
     *         'type' => 'deflate',      // 'default' or 'deflate'
     *         'use_igbinary' => true    // requires ext-igbinary
     *     ]
     * );
     * </code>
     *
     * Marshaller types:
     * - 'default': Standard serialization with optional igbinary support
     * - 'deflate': Compression using zlib (reduces memory usage)
     */
    public function __construct(
        private readonly string $dsn,
        private readonly array $options = [],
        private readonly int $defaultLifetime = 0,
        private readonly array $marshallingOptions = [],
        AbstractModule|null $module = null,
    ) {
        parent::__construct($module);
    }

    /** @throws ReflectionException */
    #[Override]
    protected function configure(): void
    {
        $this->bind()->annotatedWith(RedisDsn::class)->toInstance($this->dsn);
        $this->bind()->annotatedWith(RedisDsnOptions::class)->toInstance($this->options);
        $this->bind()->annotatedWith(MarshallerOptions::class)->toInstance($this->marshallingOptions);
        $this->bind(ProviderInterface::class)->annotatedWith('redis')->to(RedisDsnProvider::class);
        $this->bind()->annotatedWith('redis')->toProvider(RedisDsnProvider::class);
        $this->bind()->annotatedWith('defaultLifetime')->toInstance($this->defaultLifetime > 0 ? $this->defaultLifetime : self::UNSET_LIFETIME);
        $this->bind()->annotatedWith('tagLifetime')->toInstance(self::TAG_LIFETIME);
        $this->bind()->annotatedWith('knownTagVersionsTtl')->toInstance(0.0);
        $this->bind(ProviderInterface::class)->annotatedWith('marshaller')->to(MarshallerProvider::class);
        $this->bind(MarshallerInterface::class)->annotatedWith('marshaller')->toProvider(MarshallerProvider::class);
        $this->bind(LoggerInterface::class)->annotatedWith('poolError')->to(PoolErrorLogger::class);
        // The adapters report backend failures to a PSR-3 logger instead of throwing, so the
        // cache log is given to them: without this a store that is down looks like a cold one.
        // Singleton: entries and tags share one adapter, so a process opens one connection.
        $this->bind(AdapterInterface::class)->annotatedWith(self::ITEMS_POOL)->toConstructor(
            RedisAdapter::class,
            [
                'redis' => 'redis',
                'namespace' => CacheNamespace::class,
                'defaultLifetime' => 'defaultLifetime',
                'marshaller' => 'marshaller',
            ],
            (new InjectionPoints())->addMethod('setLogger', 'poolError'),
        )->in(Scope::SINGLETON);
        $this->bind(AdapterInterface::class)->annotatedWith(self::TAGS_POOL)->toConstructor(
            ExpiringTags::class,
            ['pool' => self::ITEMS_POOL, 'lifetime' => 'tagLifetime'],
        );
        // knownTagVersionsTtl 0: a purge by one worker is seen by the next read of every other worker.
        $this->bind(TagAwareAdapterInterface::class)->annotatedWith(ResourceObjectPool::class)->toConstructor(
            TagAwareAdapter::class,
            [
                'itemsPool' => self::ITEMS_POOL,
                'tagsPool' => self::TAGS_POOL,
                'knownTagVersionsTtl' => 'knownTagVersionsTtl',
            ],
            (new InjectionPoints())->addMethod('setLogger', 'poolError'),
        );
    }
}
