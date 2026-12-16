<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\RepositoryModule\Annotation\ResourceObjectPool;
use Memcached;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Ray\Compiler\CompiledInjector;
use Ray\Compiler\Compiler;
use Ray\Di\Exception\EnvNotFound;
use Ray\Di\Injector;
use Ray\PsrCacheModule\MemcachedProvider;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;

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

#[RequiresPhpExtension('memcached')]
final class StorageMemcachedEnvModuleTest extends TestCase
{
    private const string ENV_SERVERS = 'BQR_TEST_MEMCACHED_SERVERS';

    private string|false $savedServersEnv = false;

    /** @var list<string> */
    private array $tempDirs = [];

    protected function setUp(): void
    {
        $this->savedServersEnv = getenv(self::ENV_SERVERS);
        putenv(self::ENV_SERVERS);
    }

    protected function tearDown(): void
    {
        putenv($this->savedServersEnv === false ? self::ENV_SERVERS : self::ENV_SERVERS . '=' . $this->savedServersEnv);
        $this->savedServersEnv = false;

        foreach ($this->tempDirs as $dir) {
            $this->removeDir($dir);
        }

        $this->tempDirs = [];
    }

    public function testResolvesServersFromEnvWithBinaryProtocol(): void
    {
        putenv(self::ENV_SERVERS . '=mem1.example.test:11211:33,mem2.example.test:11212:67');

        $module = new QueryRepositoryModule();
        $module->override(new StorageMemcachedEnvModule(self::ENV_SERVERS));
        $injector = new Injector($module);

        $pool = $injector->getInstance(TagAwareAdapterInterface::class, ResourceObjectPool::class);
        $this->assertInstanceOf(TagAwareAdapter::class, $pool);

        $provider = $injector->getInstance(MemcachedProvider::class, ResourceObjectPool::class);
        $memcached = $provider->get();
        $this->assertSame(1, $memcached->getOption(Memcached::OPT_BINARY_PROTOCOL));
        $this->assertSame(
            [
                ['host' => 'mem1.example.test', 'port' => 11211, 'type' => 'TCP'],
                ['host' => 'mem2.example.test', 'port' => 11212, 'type' => 'TCP'],
            ],
            $memcached->getServerList(),
        );
    }

    public function testMissingEnvThrowsEnvNotFound(): void
    {
        $module = new QueryRepositoryModule();
        $module->override(new StorageMemcachedEnvModule(self::ENV_SERVERS));

        $this->expectException(EnvNotFound::class);
        (new Injector($module))->getInstance(TagAwareAdapterInterface::class, ResourceObjectPool::class);
    }

    public function testCompiledContainerDoesNotContainServersAndReadsEnvAtRuntime(): void
    {
        $scriptDir = $this->tempDir();
        putenv(self::ENV_SERVERS . '=compile-time-secret-mem.internal:11211:50');

        $module = ModuleFactory::getInstance('FakeVendor\HelloWorld');
        $module->override(new StorageMemcachedEnvModule(self::ENV_SERVERS));
        (new Compiler())->compile($module, $scriptDir);

        $compiledFiles = glob($scriptDir . '/*.php');
        $this->assertNotFalse($compiledFiles);
        $this->assertNotEmpty($compiledFiles);
        foreach ($compiledFiles as $file) {
            $contents = (string) file_get_contents($file);
            $this->assertStringNotContainsString('compile-time-secret-mem.internal', $contents, sprintf('%s leaked Memcached host', $file));
        }

        putenv(self::ENV_SERVERS . '=runtime-mem.example.test:11213:100');
        $provider = (new CompiledInjector($scriptDir))->getInstance(MemcachedProvider::class, ResourceObjectPool::class);
        $servers = $provider->get()->getServerList();

        $this->assertSame([['host' => 'runtime-mem.example.test', 'port' => 11213, 'type' => 'TCP']], $servers);
    }

    public function testProdQueryRepositoryModuleKeepsMemcachedPool(): void
    {
        putenv(self::ENV_SERVERS . '=prod-mem.example.test:11211');

        $app = new QueryRepositoryModule();
        $app->override(new StorageMemcachedEnvModule(self::ENV_SERVERS));
        $injector = new Injector(new ProdQueryRepositoryModule($app));

        $pool = $injector->getInstance(TagAwareAdapterInterface::class, ResourceObjectPool::class);
        $this->assertInstanceOf(TagAwareAdapter::class, $pool);

        $provider = $injector->getInstance(MemcachedProvider::class, ResourceObjectPool::class);
        $this->assertSame([['host' => 'prod-mem.example.test', 'port' => 11211, 'type' => 'TCP']], $provider->get()->getServerList());
    }

    /** @return non-empty-string */
    private function tempDir(): string
    {
        $dir = sys_get_temp_dir() . '/bqr-memcached-env-test-' . bin2hex(random_bytes(8));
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
