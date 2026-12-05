<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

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
        $this->install(new StorageRedisPoolModule($this->options, $this->defaultLifetime, $this->marshallingOptions));
    }
}
