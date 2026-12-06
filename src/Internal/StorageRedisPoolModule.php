<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal;

use BEAR\QueryRepository\Log\PoolErrorLogger;
use BEAR\RepositoryModule\Annotation\MarshallerOptions;
use BEAR\RepositoryModule\Annotation\RedisDsnOptions;
use BEAR\RepositoryModule\Annotation\ResourceObjectPool;
use Override;
use Psr\Log\LoggerInterface;
use Ray\Di\AbstractModule;
use Ray\Di\InjectionPoints;
use Ray\Di\Scope;
use Ray\PsrCacheModule\Annotation\CacheNamespace;
use ReflectionException;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;
use Symfony\Component\Cache\Marshaller\MarshallerInterface;

/**
 * Shared Redis pool wiring installed by StorageRedisEnvModule and StorageRedisDsnModule
 *
 * @internal
 */
final class StorageRedisPoolModule extends AbstractModule
{
    /** Every key needs a TTL: `volatile-*` eviction and a Redis without `maxmemory` free memory only through expiry */
    private const int UNSET_LIFETIME = 8_640_000;
    private const int TAG_LIFETIME = 31_536_000;

    /** Own names: `ProdQueryRepositoryModule` binds `ResourceObjectPool` to the local cache */
    private const string ITEMS_POOL = 'redisItemsPool';
    private const string TAGS_POOL = 'redisTagsPool';

    /**
     * @param array<string, bool|int|string|array<string, mixed>|null> $options            Redis DSN Options
     * @param int                                                      $defaultLifetime    Lifetime in seconds of an entry saved without one; 0 keeps it 8640000 seconds (100 days)
     * @param array<string, mixed>                                     $marshallingOptions Marshalling options
     */
    public function __construct(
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
        $this->bind()->annotatedWith(RedisDsnOptions::class)->toInstance($this->options);
        $this->bind()->annotatedWith(MarshallerOptions::class)->toInstance($this->marshallingOptions);
        $this->bind()->annotatedWith('redis')->toProvider(RedisDsnProvider::class);
        $this->bind()->annotatedWith('defaultLifetime')->toInstance($this->defaultLifetime > 0 ? $this->defaultLifetime : self::UNSET_LIFETIME);
        $this->bind()->annotatedWith('tagLifetime')->toInstance(self::TAG_LIFETIME);
        $this->bind()->annotatedWith('knownTagVersionsTtl')->toInstance(0.0);
        $this->bind(MarshallerInterface::class)->annotatedWith('marshaller')->toProvider(MarshallerProvider::class);
        $this->bind(LoggerInterface::class)->annotatedWith('poolError')->to(PoolErrorLogger::class);
        // The adapters log backend failures instead of throwing; without this a store that is down looks cold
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
        // knownTagVersionsTtl 0: a purge is seen by every worker's next read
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
