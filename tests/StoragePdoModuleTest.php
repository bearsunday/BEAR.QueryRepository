<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\QueryRepository\Exception\CacheStoreException;
use BEAR\QueryRepository\Log\Context\PoolErrorContext;
use BEAR\RepositoryModule\Annotation\CacheLog;
use BEAR\RepositoryModule\Annotation\ResourceObjectPool;
use BEAR\Resource\ResourceInterface;
use BEAR\Resource\Uri;
use FakeVendor\HelloWorld\Resource\App\User;
use Koriym\SemanticLogger\SemanticLoggerInterface;
use LogicException;
use PDO;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Ray\Compiler\CompiledInjector;
use Ray\Compiler\Compiler;
use Ray\Di\AbstractModule;
use Ray\Di\Exception\EnvNotFound;
use Ray\Di\Injector;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\PdoTagAwareAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;
use Symfony\Component\Cache\CacheItem;
use Symfony\Component\Cache\Marshaller\DefaultMarshaller;
use Symfony\Component\Cache\Marshaller\DeflateMarshaller;

use function assert;
use function bin2hex;
use function class_exists;
use function file_get_contents;
use function getenv;
use function glob;
use function is_dir;
use function is_file;
use function mkdir;
use function putenv;
use function random_bytes;
use function rmdir;
use function sprintf;
use function sys_get_temp_dir;
use function unlink;

use const GLOB_BRACE;

final class StoragePdoModuleTest extends TestCase
{
    use SemanticLogTreeTrait;

    private const string ENV_DSN = 'BQR_TEST_PDO_DSN';
    private const string ENV_USER = 'BQR_TEST_PDO_USER';
    private const string ENV_PASS = 'BQR_TEST_PDO_PASS';

    /** @var array<string, string|false> */
    private array $savedEnv = [];

    /** @var list<string> */
    private array $tempDirs = [];

    protected function setUp(): void
    {
        foreach ([self::ENV_DSN, self::ENV_USER, self::ENV_PASS] as $name) {
            $this->savedEnv[$name] = getenv($name);
            putenv($name);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }

        $this->savedEnv = [];

        foreach ($this->tempDirs as $dir) {
            $this->removeDir($dir);
        }

        $this->tempDirs = [];
    }

    public function testThrowsLogicExceptionWhenPdoTagAwareAdapterIsUnavailable(): void
    {
        if (class_exists(PdoTagAwareAdapter::class)) {
            $this->markTestSkipped('PdoTagAwareAdapter is available on symfony/cache >= 8.2.');
        }

        $this->expectException(LogicException::class);
        new StoragePdoModule(self::ENV_DSN);
    }

    #[RequiresPhpExtension('pdo_sqlite')]
    public function testSaveHitInvalidateAndPrune(): void
    {
        $this->requirePdoTagAwareAdapter();

        $dbPath = $this->tempDir() . '/cache.sqlite';
        putenv(self::ENV_DSN . '=sqlite:' . $dbPath);

        $module = new QueryRepositoryModule();
        $module->override(new StoragePdoModule(self::ENV_DSN));
        $injector = new Injector($module);

        $pool = $injector->getInstance(TagAwareAdapterInterface::class, ResourceObjectPool::class);
        $this->assertInstanceOf(PdoTagAwareAdapter::class, $pool);
        $this->assertSame($pool, $injector->getInstance(TagAwareAdapterInterface::class, ResourceObjectPool::class));

        $item = $pool->getItem('entry-1')->set('payload')->tag(['tag-a', 'tag-b']);
        $this->assertTrue($pool->save($item));
        $this->assertTrue($pool->getItem('entry-1')->isHit());
        $this->assertSame('payload', $pool->getItem('entry-1')->get());

        $pdo = new PDO('sqlite:' . $dbPath);
        $this->assertSame(8_640_000, $this->queryInt($pdo, 'SELECT item_lifetime FROM cache_items'));
        $this->assertSame(2, $this->queryInt($pdo, 'SELECT COUNT(*) FROM cache_tags'));

        $this->assertTrue($pool->invalidateTags(['tag-a']));
        $this->assertFalse($pool->getItem('entry-1')->isHit());
        $this->assertSame(0, $this->queryInt($pdo, 'SELECT COUNT(*) FROM cache_items'));
        $this->assertSame(2, $this->queryInt($pdo, 'SELECT COUNT(*) FROM cache_tags'), 'invalidateTags leaves orphaned tag rows until prune()');

        $this->assertTrue($pool->prune());
        $this->assertSame(0, $this->queryInt($pdo, 'SELECT COUNT(*) FROM cache_tags'));
    }

    #[RequiresPhpExtension('pdo_sqlite')]
    public function testExplicitZeroDefaultLifetimePersistsWithoutExpiry(): void
    {
        $this->requirePdoTagAwareAdapter();

        $dbPath = $this->tempDir() . '/persistent.sqlite';
        putenv(self::ENV_DSN . '=sqlite:' . $dbPath);

        $module = new QueryRepositoryModule();
        $module->override(new StoragePdoModule(self::ENV_DSN, defaultLifetime: 0));
        $pool = (new Injector($module))->getInstance(TagAwareAdapterInterface::class, ResourceObjectPool::class);
        assert($pool instanceof PdoTagAwareAdapter);

        $this->assertTrue($pool->save($pool->getItem('forever')->set('data')->tag(['t1'])));
        $this->assertTrue($pool->prune());
        $this->assertTrue($pool->getItem('forever')->isHit());

        $pdo = new PDO('sqlite:' . $dbPath);
        $this->assertNull($this->queryScalar($pdo, 'SELECT item_lifetime FROM cache_items'));
    }

    #[RequiresPhpExtension('pdo_sqlite')]
    public function testMissingEnvThrowsEnvNotFound(): void
    {
        $this->requirePdoTagAwareAdapter();

        $module = new QueryRepositoryModule();
        $module->override(new StoragePdoModule(self::ENV_DSN));

        $this->expectException(EnvNotFound::class);
        (new Injector($module))->getInstance(TagAwareAdapterInterface::class, ResourceObjectPool::class);
    }

    #[RequiresPhpExtension('pdo_sqlite')]
    public function testUsernameAndPasswordEnvAreMergedIntoAdapterOptions(): void
    {
        $this->requirePdoTagAwareAdapter();

        $dbPath = $this->tempDir() . '/creds.sqlite';
        putenv(self::ENV_DSN . '=sqlite:' . $dbPath);
        putenv(self::ENV_USER . '=secret-user');
        putenv(self::ENV_PASS . '=secret-pass');

        $module = new QueryRepositoryModule();
        $module->override(new StoragePdoModule(
            dsnEnv: self::ENV_DSN,
            usernameEnv: self::ENV_USER,
            passwordEnv: self::ENV_PASS,
            options: [
                'db_table' => 'custom_items',
                'db_tags_table' => 'custom_tags',
                'db_tags_tag_index_name' => 'idx_custom_tags',
            ],
        ));

        $pool = (new Injector($module))->getInstance(TagAwareAdapterInterface::class, ResourceObjectPool::class);
        $this->assertInstanceOf(PdoTagAwareAdapter::class, $pool);
        $this->assertSame('secret-user', $this->readProperty($pool, 'username'));
        $this->assertSame('secret-pass', $this->readProperty($pool, 'password'));
        $this->assertSame('custom_items', $this->readProperty($pool, 'table'));
        $this->assertSame('custom_tags', $this->readProperty($pool, 'tagsTable'));
        $this->assertSame('idx_custom_tags', $this->readProperty($pool, 'tagIdxName'));
    }

    #[RequiresPhpExtension('pdo_sqlite')]
    public function testCompiledContainerDoesNotContainDsnOrCredentialsAndReadsEnvAtRuntime(): void
    {
        $this->requirePdoTagAwareAdapter();

        $dir = $this->tempDir();
        $scriptDir = $dir . '/di';
        mkdir($scriptDir);

        $firstDb = $dir . '/first-secret-db.sqlite';
        $secondDb = $dir . '/second-runtime-db.sqlite';
        putenv(self::ENV_DSN . '=sqlite:' . $firstDb);
        putenv(self::ENV_USER . '=compile-time-user-token');
        putenv(self::ENV_PASS . '=compile-time-pass-token');

        $module = ModuleFactory::getInstance('FakeVendor\HelloWorld');
        $module->override(new StoragePdoModule(
            dsnEnv: self::ENV_DSN,
            usernameEnv: self::ENV_USER,
            passwordEnv: self::ENV_PASS,
        ));
        (new Compiler())->compile($module, $scriptDir);

        $compiledFiles = glob($scriptDir . '/*.php');
        $this->assertNotFalse($compiledFiles);
        $this->assertNotEmpty($compiledFiles);
        foreach ($compiledFiles as $file) {
            $contents = (string) file_get_contents($file);
            $this->assertStringNotContainsString('first-secret-db', $contents, sprintf('%s leaked DSN', $file));
            $this->assertStringNotContainsString('compile-time-user-token', $contents, sprintf('%s leaked username', $file));
            $this->assertStringNotContainsString('compile-time-pass-token', $contents, sprintf('%s leaked password', $file));
        }

        // Switch DSN after compilation: CompiledInjector must resolve the new runtime env value.
        putenv(self::ENV_DSN . '=sqlite:' . $secondDb);
        $pool = (new CompiledInjector($scriptDir))->getInstance(TagAwareAdapterInterface::class, ResourceObjectPool::class);
        $this->assertInstanceOf(PdoTagAwareAdapter::class, $pool);
        $this->assertTrue($pool->save($pool->getItem('runtime-key')->set('hello')->tag(['runtime-tag'])));

        $this->assertFileDoesNotExist($firstDb);
        $this->assertFileExists($secondDb);
    }

    #[RequiresPhpExtension('pdo_sqlite')]
    public function testProdQueryRepositoryModuleKeepsPdoPool(): void
    {
        $this->requirePdoTagAwareAdapter();

        $dbPath = $this->tempDir() . '/prod.sqlite';
        putenv(self::ENV_DSN . '=sqlite:' . $dbPath);

        $app = new QueryRepositoryModule();
        $app->override(new StoragePdoModule(self::ENV_DSN));
        $pool = (new Injector(new ProdQueryRepositoryModule($app)))->getInstance(TagAwareAdapterInterface::class, ResourceObjectPool::class);

        $this->assertInstanceOf(PdoTagAwareAdapter::class, $pool);
        $this->assertTrue($pool->save($pool->getItem('prod-entry')->set('ok')->tag(['prod-tag'])));
        $this->assertTrue($pool->getItem('prod-entry')->isHit());
    }

    #[RequiresPhpExtension('pdo_sqlite')]
    public function testMarshallerDefaultsToDeflateAndRespectsOptions(): void
    {
        $this->requirePdoTagAwareAdapter();

        putenv(self::ENV_DSN . '=sqlite::memory:');

        $defaultModule = new QueryRepositoryModule();
        $defaultModule->override(new StoragePdoModule(self::ENV_DSN));
        $defaultPool = (new Injector($defaultModule))->getInstance(TagAwareAdapterInterface::class, ResourceObjectPool::class);
        assert($defaultPool instanceof PdoTagAwareAdapter);
        $this->assertInstanceOf(DeflateMarshaller::class, $this->readProperty($defaultPool, 'marshaller'));

        $plainModule = new QueryRepositoryModule();
        $plainModule->override(new StoragePdoModule(self::ENV_DSN, marshallingOptions: ['enabled' => false]));
        $plainPool = (new Injector($plainModule))->getInstance(TagAwareAdapterInterface::class, ResourceObjectPool::class);
        assert($plainPool instanceof PdoTagAwareAdapter);
        $this->assertInstanceOf(DefaultMarshaller::class, $this->readProperty($plainPool, 'marshaller'));
    }

    #[RequiresPhpExtension('pdo_sqlite')]
    public function testCacheVersionNamespaceAppliesToPdoKeys(): void
    {
        $this->requirePdoTagAwareAdapter();

        $dbPath = $this->tempDir() . '/ns.sqlite';
        putenv(self::ENV_DSN . '=sqlite:' . $dbPath);

        $module = new QueryRepositoryModule();
        $module->override(new CacheVersionModule('v2'));
        $module->override(new StoragePdoModule(self::ENV_DSN));
        $pool = (new Injector($module))->getInstance(TagAwareAdapterInterface::class, ResourceObjectPool::class);
        assert($pool instanceof PdoTagAwareAdapter);

        $this->assertTrue($pool->save($pool->getItem('k')->set('v')->tag(['t'])));
        $pdo = new PDO('sqlite:' . $dbPath);
        $itemId = $this->queryString($pdo, 'SELECT item_id FROM cache_items');
        $this->assertStringStartsWith('v2:', $itemId);
    }

    #[RequiresPhpExtension('pdo_sqlite')]
    public function testFailedTagWriteDoesNotLeaveUntaggedEntryInResourceStorage(): void
    {
        $this->requirePdoTagAwareAdapter();

        $dbPath = $this->tempDir() . '/partial-write.sqlite';
        putenv(self::ENV_DSN . '=sqlite:' . $dbPath);

        $module = ModuleFactory::getInstance('FakeVendor\HelloWorld');
        $module->override(new StoragePdoModule(self::ENV_DSN, defaultLifetime: 0));
        $injector = new Injector($module);

        $storage = $injector->getInstance(ResourceStorageInterface::class);
        $logger = $injector->getInstance(SemanticLoggerInterface::class, CacheLog::class);

        // Seed the schema with one valid write so cache_tags exists before installing the failing trigger.
        $seed = new User();
        $seed->uri = new Uri('app://self/user?id=1');
        $seed->body = ['id' => 1];
        $this->assertTrue($storage->saveValue($seed, 0));

        $pdo = new PDO('sqlite:' . $dbPath);
        $pdo->exec("CREATE TRIGGER fail_tag_insert BEFORE INSERT ON cache_tags BEGIN SELECT RAISE(ABORT, 'tag write failed'); END;");

        $ro = new User();
        $ro->uri = new Uri('app://self/user?id=2');
        $ro->body = ['id' => 2];

        $this->assertFalse($storage->saveValue($ro, 0));
        $this->assertNull($storage->get($ro->uri), 'a failed tag write must not leave an untagged entry readable');
        $this->assertSame(1, $this->queryInt($pdo, 'SELECT COUNT(*) FROM cache_items'));

        $tree = $this->flushAndValidate($logger);
        $this->assertContains(PoolErrorContext::TYPE, self::collectTypes($tree), 'PdoTagAwareAdapter failures are recorded through PoolErrorLogger');
    }

    #[RequiresPhpExtension('pdo_sqlite')]
    public function testResourceGetAndPurgeEndToEndWithSqlite(): void
    {
        $this->requirePdoTagAwareAdapter();

        $dbPath = $this->tempDir() . '/e2e.sqlite';
        putenv(self::ENV_DSN . '=sqlite:' . $dbPath);

        $module = ModuleFactory::getInstance('FakeVendor\HelloWorld');
        $module->override(new StoragePdoModule(self::ENV_DSN));
        $injector = new Injector($module, __DIR__ . '/tmp');
        $resource = $injector->getInstance(ResourceInterface::class);
        $repository = $injector->getInstance(QueryRepositoryInterface::class);

        $first = $resource->get('app://self/user?id=1');
        $second = $resource->get('app://self/user?id=1');
        $this->assertSame($first->body, $second->body);

        $repository->purge(new Uri('app://self/user?id=1'));
        $pdo = new PDO('sqlite:' . $dbPath);
        $this->assertSame(0, $this->queryInt($pdo, 'SELECT COUNT(*) FROM cache_items'));
    }

    #[RequiresPhpExtension('pdo_sqlite')]
    public function testUnreachablePdoDegradesGetAndThrowsCacheStoreExceptionOnDirectWrite(): void
    {
        $this->requirePdoTagAwareAdapter();

        putenv(self::ENV_DSN . '=sqlite:' . $this->tempDir() . '/nonexistent/cache.sqlite');

        $module = ModuleFactory::getInstance('FakeVendor\HelloWorld');
        $module->override(new StoragePdoModule(self::ENV_DSN));
        $injector = new Injector($module, __DIR__ . '/tmp');

        $resource = $injector->getInstance(ResourceInterface::class);
        $ro = @$resource->get('app://self/user?id=1');
        $this->assertSame(200, $ro->code);

        $storage = $injector->getInstance(ResourceStorageInterface::class);
        $direct = new User();
        $direct->uri = new Uri('app://self/user?id=1');
        $direct->body = ['id' => 1];

        $this->expectException(CacheStoreException::class);
        $storage->saveValue($direct, 0);
    }

    public function testThrowingSaveCleansUpNativePoolAndPreservesOriginalError(): void
    {
        $throwingPool = new class implements TagAwareAdapterInterface {
            /** @var list<string> */
            public array $deletedKeys = [];
            private TagAwareAdapter $items;

            public function __construct()
            {
                $this->items = new TagAwareAdapter(new ArrayAdapter());
            }

            public function getItem(mixed $key): CacheItem
            {
                return $this->items->getItem((string) $key);
            }

            /** @return iterable<string, CacheItem> */
            public function getItems(array $keys = []): iterable
            {
                return [];
            }

            public function hasItem(mixed $key): bool
            {
                return false;
            }

            public function clear(string $prefix = ''): bool
            {
                return true;
            }

            public function deleteItem(mixed $key): bool
            {
                $this->deletedKeys[] = (string) $key;

                throw new RuntimeException('cleanup failed');
            }

            public function deleteItems(array $keys): bool
            {
                return true;
            }

            public function save(CacheItemInterface $item): bool
            {
                throw new RuntimeException('tag write threw');
            }

            public function saveDeferred(CacheItemInterface $item): bool
            {
                return false;
            }

            public function commit(): bool
            {
                return false;
            }

            public function invalidateTags(array $tags): bool
            {
                return true;
            }
        };

        $module = ModuleFactory::getInstance('FakeVendor\HelloWorld');
        $module->override(new class ($throwingPool) extends AbstractModule {
            public function __construct(private readonly TagAwareAdapterInterface $pool)
            {
                parent::__construct();
            }

            protected function configure(): void
            {
                $this->bind(TagAwareAdapterInterface::class)->annotatedWith(ResourceObjectPool::class)->toInstance($this->pool);
            }
        });

        $storage = (new Injector($module, __DIR__ . '/tmp'))->getInstance(ResourceStorageInterface::class);
        $ro = new User();
        $ro->uri = new Uri('app://self/user?id=99');
        $ro->body = ['id' => 99];

        try {
            $storage->saveValue($ro, 0);
            $this->fail('Expected CacheStoreException');
        } catch (CacheStoreException $e) {
            $this->assertSame('tag write threw', $e->getMessage());
            $this->assertSame('tag write threw', $e->getPrevious()?->getMessage());
            $this->assertCount(1, $throwingPool->deletedKeys);
            $this->assertStringStartsWith('ro-', $throwingPool->deletedKeys[0]);
        }
    }

    private function queryInt(PDO $pdo, string $sql): int
    {
        $value = $this->queryScalar($pdo, $sql);
        $this->assertIsNumeric($value);

        return (int) $value;
    }

    private function queryString(PDO $pdo, string $sql): string
    {
        $value = $this->queryScalar($pdo, $sql);
        $this->assertIsString($value);

        return $value;
    }

    private function queryScalar(PDO $pdo, string $sql): mixed
    {
        $stmt = $pdo->query($sql);
        $this->assertNotFalse($stmt);

        return $stmt->fetchColumn();
    }

    private function requirePdoTagAwareAdapter(): void
    {
        if (! class_exists(PdoTagAwareAdapter::class)) {
            $this->markTestSkipped('PdoTagAwareAdapter requires symfony/cache >= 8.2.');
        }
    }

    private function readProperty(object $object, string $property): mixed
    {
        return (new ReflectionProperty($object, $property))->getValue($object);
    }

    private function tempDir(): string
    {
        $dir = sys_get_temp_dir() . '/bqr-pdo-test-' . bin2hex(random_bytes(8));
        mkdir($dir, 0777, true);
        $this->tempDirs[] = $dir;

        return $dir;
    }

    private function removeDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        $entries = glob($dir . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [];
        foreach ($entries as $entry) {
            if (is_dir($entry)) {
                $this->removeDir($entry);
                continue;
            }

            if (is_file($entry)) {
                @unlink($entry);
            }
        }

        @rmdir($dir);
    }
}
