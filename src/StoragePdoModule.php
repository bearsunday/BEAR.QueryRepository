<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\QueryRepository\Log\PoolErrorLogger;
use BEAR\RepositoryModule\Annotation\MarshallerOptions;
use BEAR\RepositoryModule\Annotation\ResourceObjectPool;
use LogicException;
use Override;
use Psr\Log\LoggerInterface;
use Ray\Di\AbstractModule;
use Ray\Di\EnvProvider;
use Ray\Di\InjectionPoints;
use Ray\Di\ProviderInterface;
use Ray\Di\Scope;
use Ray\PsrCacheModule\Annotation\CacheNamespace;
use ReflectionException;
use Symfony\Component\Cache\Adapter\PdoTagAwareAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;
use Symfony\Component\Cache\Marshaller\MarshallerInterface;

use function class_exists;
use function max;

/**
 * Provides TagAwareAdapterInterface-ResourceObjectPool::class backed by Symfony's PdoTagAwareAdapter
 */
final class StoragePdoModule extends AbstractModule
{
    /**
     * Finite default so entries saved without a TTL (such as donut templates) are still eligible
     * for prune(); pass defaultLifetime: 0 explicitly when the URL space is bounded.
     */
    private const DEFAULT_LIFETIME = 8_640_000;

    private const DSN_BINDING = 'pdoDsn';
    private const RAW_OPTIONS_BINDING = 'pdoRawOptions';
    private const USERNAME_BINDING = 'pdoUsername';
    private const PASSWORD_BINDING = 'pdoPassword';
    private const OPTIONS_BINDING = 'pdoOptions';
    private const DEFAULT_LIFETIME_BINDING = 'pdoDefaultLifetime';

    /**
     * @param string               $dsnEnv             Environment variable name holding the PDO DSN (e.g. 'CACHE_PDO_DSN')
     * @param string|null          $usernameEnv        Optional environment variable name holding the DB username
     * @param string|null          $passwordEnv        Optional environment variable name holding the DB password
     * @param array<string, mixed> $options            Symfony PdoTagAwareAdapter options (db_table, db_tags_table, db_connection_options, etc.)
     * @param int                  $defaultLifetime    Lifetime in seconds for entries without one (default 8640000 = 100 days; pass 0 for no expiry)
     * @param array<string, mixed> $marshallingOptions Marshalling options (empty enables deflate compression)
     */
    public function __construct(
        private readonly string $dsnEnv,
        private readonly string|null $usernameEnv = null,
        private readonly string|null $passwordEnv = null,
        private readonly array $options = [],
        private readonly int $defaultLifetime = self::DEFAULT_LIFETIME,
        private readonly array $marshallingOptions = [],
        AbstractModule|null $module = null,
    ) {
        if (! class_exists(PdoTagAwareAdapter::class)) {
            throw new LogicException('StoragePdoModule requires symfony/cache ^8.2 (PdoTagAwareAdapter).'); // @codeCoverageIgnore
        }

        parent::__construct($module);
    }

    /** @throws ReflectionException */
    #[Override]
    protected function configure(): void
    {
        $this->bind()->annotatedWith(self::DSN_BINDING)->toProvider(EnvProvider::class, $this->dsnEnv);
        $this->bind()->annotatedWith(self::RAW_OPTIONS_BINDING)->toInstance($this->options);
        $this->bindOptionalEnv(self::USERNAME_BINDING, $this->usernameEnv);
        $this->bindOptionalEnv(self::PASSWORD_BINDING, $this->passwordEnv);
        $this->bind()->annotatedWith(self::OPTIONS_BINDING)->toProvider(PdoOptionsProvider::class);
        $this->bind()->annotatedWith(self::DEFAULT_LIFETIME_BINDING)->toInstance(max(0, $this->defaultLifetime));
        $this->bind()->annotatedWith(MarshallerOptions::class)->toInstance($this->marshallingOptions);
        $this->bind(ProviderInterface::class)->annotatedWith('marshaller')->to(MarshallerProvider::class);
        $this->bind(MarshallerInterface::class)->annotatedWith('marshaller')->toProvider(MarshallerProvider::class);
        $this->bind(LoggerInterface::class)->annotatedWith('poolError')->to(PoolErrorLogger::class);
        $this->bind(TagAwareAdapterInterface::class)->annotatedWith(ResourceObjectPool::class)->toConstructor(
            PdoTagAwareAdapter::class,
            [
                'connOrDsn' => self::DSN_BINDING,
                'namespace' => CacheNamespace::class,
                'defaultLifetime' => self::DEFAULT_LIFETIME_BINDING,
                'options' => self::OPTIONS_BINDING,
                'marshaller' => 'marshaller',
            ],
            (new InjectionPoints())->addMethod('setLogger', 'poolError'),
        )->in(Scope::SINGLETON);
    }

    /** @param non-empty-string $qualifier */
    private function bindOptionalEnv(string $qualifier, string|null $envName): void
    {
        if ($envName === null) {
            $this->bind()->annotatedWith($qualifier)->toInstance(null);

            return;
        }

        $this->bind()->annotatedWith($qualifier)->toProvider(EnvProvider::class, $envName);
    }
}
