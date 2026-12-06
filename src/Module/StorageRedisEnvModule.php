<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\QueryRepository\Internal\StorageRedisPoolModule;
use BEAR\RepositoryModule\Annotation\RedisDsn;
use Override;
use Ray\Di\AbstractModule;
use Ray\Di\EnvProvider;
use ReflectionException;

/**
 * Provides TagAwareAdapterInterface-ResourceObjectPool::class backed by Redis, resolving the DSN from an environment variable at runtime
 */
final class StorageRedisEnvModule extends AbstractModule
{
    /**
     * @param string                                                   $dsnEnv             Environment variable name holding the Redis DSN (e.g. 'REDIS_DSN')
     * @param array<string, bool|int|string|array<string, mixed>|null> $options            Redis DSN Options
     * @param int                                                      $defaultLifetime    Lifetime in seconds of an entry saved without one; 0 keeps it 8640000 seconds (100 days)
     * @param array<string, mixed>                                     $marshallingOptions Marshalling options
     */
    public function __construct(
        private readonly string $dsnEnv,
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
        $this->bind()->annotatedWith(RedisDsn::class)->toProvider(EnvProvider::class, $this->dsnEnv);
        $this->install(new StorageRedisPoolModule($this->options, $this->defaultLifetime, $this->marshallingOptions));
    }
}
