<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\QueryRepository\Internal\StorageRedisPoolModule;
use BEAR\RepositoryModule\Annotation\RedisDsn;
use Override;
use Ray\Di\AbstractModule;
use ReflectionException;

/**
 * Provides TagAwareAdapterInterface-ResourceObjectPool::class backed by Redis
 *
 * @deprecated Use StorageRedisEnvModule so DSN credentials are read from the environment at runtime instead of being compiled into DI bindings.
 */
final class StorageRedisDsnModule extends AbstractModule
{
    /**
     * @param string                                                   $dsn                Redis DSN
     * @param array<string, bool|int|string|array<string, mixed>|null> $options            Redis DSN Options
     * @param int                                                      $defaultLifetime    Lifetime in seconds of an entry saved without one; 0 keeps it 8640000 seconds (100 days)
     * @param array<string, mixed>                                     $marshallingOptions Empty compresses with deflate; given options apply as they are, a marshaller only with `'enabled' => true` (type 'default' or 'deflate')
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
        $this->install(new StorageRedisPoolModule($this->options, $this->defaultLifetime, $this->marshallingOptions));
    }
}
