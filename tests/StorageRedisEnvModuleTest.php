<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\RepositoryModule\Annotation\ResourceObjectPool;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Ray\Compiler\CompiledInjector;
use Ray\Compiler\Compiler;
use Ray\Di\Exception\EnvNotFound;
use Ray\Di\Injector;
use ReflectionProperty;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;
use Symfony\Component\Cache\Exception\InvalidArgumentException;
use Symfony\Component\Cache\Marshaller\DefaultMarshaller;
use Symfony\Component\Cache\Marshaller\DeflateMarshaller;

use function assert;
use function bin2hex;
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

#[RequiresPhpExtension('redis')]
final class StorageRedisEnvModuleTest extends TestCase
{
    private const string ENV_DSN = 'BQR_TEST_REDIS_DSN';
    private const string UNREACHABLE = 'redis://127.0.0.1:1';

    private string|false $savedDsnEnv = false;

    /** @var list<string> */
    private array $tempDirs = [];

    protected function setUp(): void
    {
        $this->savedDsnEnv = getenv(self::ENV_DSN);
        putenv(self::ENV_DSN);
    }

    protected function tearDown(): void
    {
        putenv($this->savedDsnEnv === false ? self::ENV_DSN : self::ENV_DSN . '=' . $this->savedDsnEnv);
        $this->savedDsnEnv = false;

        foreach ($this->tempDirs as $dir) {
            $this->removeDir($dir);
        }

        $this->tempDirs = [];
    }

    public function testResolvesDsnFromEnvLazily(): void
    {
        putenv(self::ENV_DSN . '=' . self::UNREACHABLE);

        $module = new QueryRepositoryModule();
        $module->override(new StorageRedisEnvModule(self::ENV_DSN));
        $pool = (new Injector($module))->getInstance(TagAwareAdapterInterface::class, ResourceObjectPool::class);

        $this->assertInstanceOf(TagAwareAdapter::class, $pool);
        $this->assertFalse($pool->getItem('key')->isHit());
    }

    public function testMissingEnvThrowsEnvNotFound(): void
    {
        $module = new QueryRepositoryModule();
        $module->override(new StorageRedisEnvModule(self::ENV_DSN));

        $this->expectException(EnvNotFound::class);
        (new Injector($module))->getInstance(TagAwareAdapterInterface::class, ResourceObjectPool::class);
    }

    public function testCompiledContainerDoesNotContainRedisDsnAndReadsEnvAtRuntime(): void
    {
        $scriptDir = $this->tempDir();
        putenv(self::ENV_DSN . '=redis://:super-secret-redis-pass@127.0.0.1:1');

        $module = ModuleFactory::getInstance('FakeVendor\HelloWorld');
        $module->override(new StorageRedisEnvModule(self::ENV_DSN));
        (new Compiler())->compile($module, $scriptDir);

        $compiledFiles = glob($scriptDir . '/*.php');
        $this->assertNotFalse($compiledFiles);
        $this->assertNotEmpty($compiledFiles);
        foreach ($compiledFiles as $file) {
            $contents = (string) file_get_contents($file);
            $this->assertStringNotContainsString('super-secret-redis-pass', $contents, sprintf('%s leaked Redis credentials', $file));
        }

        // Switching to ?lazy=0 after compile proves the new runtime env value is used on instantiation.
        putenv(self::ENV_DSN . '=' . self::UNREACHABLE . '?lazy=0');
        $this->expectException(InvalidArgumentException::class);
        (new CompiledInjector($scriptDir))->getInstance(TagAwareAdapterInterface::class, ResourceObjectPool::class);
    }

    public function testProdQueryRepositoryModuleKeepsRedisAdapterAndMarshaller(): void
    {
        putenv(self::ENV_DSN . '=' . self::UNREACHABLE);

        $app = new QueryRepositoryModule();
        $app->override(new StorageRedisEnvModule(self::ENV_DSN));
        $pool = (new Injector(new ProdQueryRepositoryModule($app)))->getInstance(TagAwareAdapterInterface::class, ResourceObjectPool::class);
        $this->assertInstanceOf(TagAwareAdapter::class, $pool);

        $itemsPool = (new ReflectionProperty($pool, 'pool'))->getValue($pool);
        $this->assertInstanceOf(RedisAdapter::class, $itemsPool);
        $this->assertInstanceOf(DeflateMarshaller::class, (new ReflectionProperty($itemsPool, 'marshaller'))->getValue($itemsPool));

        $plainApp = new QueryRepositoryModule();
        $plainApp->override(new StorageRedisEnvModule(self::ENV_DSN, marshallingOptions: ['enabled' => false]));
        $plainPool = (new Injector($plainApp))->getInstance(TagAwareAdapterInterface::class, ResourceObjectPool::class);
        assert($plainPool instanceof TagAwareAdapter);
        $plainItemsPool = (new ReflectionProperty($plainPool, 'pool'))->getValue($plainPool);
        assert($plainItemsPool instanceof RedisAdapter);
        $this->assertInstanceOf(DefaultMarshaller::class, (new ReflectionProperty($plainItemsPool, 'marshaller'))->getValue($plainItemsPool));
    }

    /** @return non-empty-string */
    private function tempDir(): string
    {
        $dir = sys_get_temp_dir() . '/bqr-redis-env-test-' . bin2hex(random_bytes(8));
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
