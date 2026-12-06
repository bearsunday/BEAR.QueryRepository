<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\QueryRepository\Internal\ResourceStorage;
use BEAR\RepositoryModule\Annotation\ResourceObjectPool;
use BEAR\Resource\AdapterInterface;
use Memcached;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Ray\Di\AbstractModule;
use Ray\Di\Injector;
use Ray\PsrCacheModule\Annotation\Shared;
use Ray\PsrCacheModule\MemcachedProvider;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;

use function bin2hex;
use function explode;
use function extension_loaded;
use function fclose;
use function fsockopen;
use function getenv;
use function is_string;
use function phpversion;
use function random_bytes;
use function sprintf;
use function version_compare;

class StorageMemcachedModuleTest extends TestCase
{
    private const MEMCACHED_DEFAULT_SERVER = '127.0.0.1:11211';
    private const ENTRY_LIFETIME_SECONDS = 60;

    protected function setUp(): void
    {
        if (! extension_loaded('memcached') || version_compare(phpversion('memcached'), '2.2.0', '<')) {
            $this->markTestSkipped('Memcached extension >= 2.2.0 is required');
        }
    }

    public function testNew(): void
    {
        // @see http://php.net/manual/en/memcached.addservers.php
        $servers = 'mem1.domain.com:11211:33,mem2.domain.com:11211:67';
        $module = new QueryRepositoryModule();
        $module->override(new StorageMemcachedModule($servers));
        $injector = (new Injector($module, __DIR__ . '/tmp'));
        $storage = $injector->getInstance(ResourceStorageInterface::class);
        $this->assertInstanceOf(ResourceStorage::class, $storage);
        $adapter = $injector->getInstance(TagAwareAdapterInterface::class, ResourceObjectPool::class);
        $this->assertInstanceOf(TagAwareAdapter::class, $adapter);
    }

    public function testResourceObjectPoolClientKeepsTheOptionsOfTheBoundMemcachedProvider(): void
    {
        $module = new QueryRepositoryModule();
        $module->override(new StorageMemcachedModule(self::MEMCACHED_DEFAULT_SERVER));
        $module->override(new class extends AbstractModule {
            protected function configure(): void
            {
                $this->bind(MemcachedProvider::class)->to(FakeKeyPrefixMemcachedProvider::class);
            }
        });
        $provider = (new Injector($module, __DIR__ . '/tmp'))->getInstance(MemcachedProvider::class, ResourceObjectPool::class);
        $this->assertInstanceOf(MemcachedProvider::class, $provider);
        $memcached = $provider->get();

        $this->assertSame(FakeKeyPrefixMemcachedProvider::KEY_PREFIX, $memcached->getOption(Memcached::OPT_PREFIX_KEY));
        $this->assertSame(1, $memcached->getOption(Memcached::OPT_BINARY_PROTOCOL));
    }

    public function testEntryStoredUnderPreviousCacheVersionIsNotRead(): void
    {
        $servers = $this->memcachedServer();
        $key = 'entry-' . bin2hex(random_bytes(8));
        $previous = $this->resourceObjectPool($servers, 'previous');
        $previous->save($previous->getItem($key)->set('stored')->expiresAfter(self::ENTRY_LIFETIME_SECONDS));

        $this->assertTrue($this->resourceObjectPool($servers, 'previous')->getItem($key)->isHit());
        $this->assertFalse($this->resourceObjectPool($servers, 'next')->getItem($key)->isHit());
    }

    public function testTaggedEntryIsReadByAnotherInjectorUntilItsTagIsInvalidated(): void
    {
        $servers = $this->memcachedServer();
        $key = 'entry-' . bin2hex(random_bytes(8));
        $tag = 'tag-' . bin2hex(random_bytes(8));
        $writer = $this->resourceObjectPool($servers, 'current');
        $writer->save($writer->getItem($key)->set('stored')->tag($tag)->expiresAfter(self::ENTRY_LIFETIME_SECONDS));

        $this->assertTrue($this->resourceObjectPool($servers, 'current')->getItem($key)->isHit());
        $this->resourceObjectPool($servers, 'current')->invalidateTags([$tag]);
        $this->assertFalse($this->resourceObjectPool($servers, 'current')->getItem($key)->isHit());
    }

    public function testAProdContextKeepsEntriesOnMemcached(): void
    {
        $servers = $this->memcachedServer();
        $key = 'entry-' . bin2hex(random_bytes(8));
        $app = new QueryRepositoryModule();
        $app->override(new StorageMemcachedModule($servers));
        $app->override(new CacheVersionModule('prod'));
        $prod = (new Injector(new ProdQueryRepositoryModule($app), __DIR__ . '/tmp'))->getInstance(TagAwareAdapterInterface::class, ResourceObjectPool::class);
        $this->assertInstanceOf(TagAwareAdapterInterface::class, $prod);

        $this->assertTrue($prod->save($prod->getItem($key)->set('stored')->tag('prod-probe')->expiresAfter(self::ENTRY_LIFETIME_SECONDS)));
        $this->assertTrue($this->resourceObjectPool($servers, 'prod')->getItem($key)->isHit());
    }

    private function memcachedServer(): string
    {
        $server = getenv('MEMCACHED_SERVER');
        $server = is_string($server) && $server !== '' ? $server : self::MEMCACHED_DEFAULT_SERVER;
        [$host, $port] = explode(':', $server);
        $connection = @fsockopen($host, (int) $port, $errno, $errstr, timeout: 1);
        if ($connection === false) {
            $this->markTestSkipped(sprintf('no Memcached server on %s', $server));
        }

        fclose($connection);

        return $server;
    }

    private function resourceObjectPool(string $servers, string $cacheVersion): TagAwareAdapterInterface
    {
        $module = new QueryRepositoryModule();
        $module->override(new StorageMemcachedModule($servers));
        $module->override(new CacheVersionModule($cacheVersion));
        $pool = (new Injector($module, __DIR__ . '/tmp'))->getInstance(TagAwareAdapterInterface::class, ResourceObjectPool::class);
        $this->assertInstanceOf(TagAwareAdapterInterface::class, $pool);

        return $pool;
    }
}
