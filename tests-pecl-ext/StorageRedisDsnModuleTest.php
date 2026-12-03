<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\RepositoryModule\Annotation\ResourceObjectPool;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Ray\Di\Injector;
use Ray\PsrCacheModule\Annotation\Shared;
use Ray\PsrCacheModule\MemcachedAdapter;
use Ray\PsrCacheModule\RedisAdapter;
use Redis;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;
use Symfony\Component\Process\Process;

use function getenv;
use function sprintf;
use function usleep;

/**
 * @requires extension redis
 */
class StorageRedisDsnModuleTest extends TestCase
{
    /** @var Process */
    private static $process;

    /** @var string */
    private $dsn;

    public static function setUpBeforeClass(): void
    {
        self::$process = new Process(['redis-server']);
        self::$process->disableOutput();
        self::$process->start();
        $maxAttempts = 10;
        $attempt = 0;
        while ($attempt < $maxAttempts) {
            if (@fsockopen('localhost', 6379)) {
                return;
            }
            usleep(100000); // 100ms
            $attempt++;
        }
        throw new \RuntimeException('Redis server failed to start');
    }

    public static function tearDownAfterClass(): void
    {
        self::$process->stop(1);
    }

    protected function setUp(): void
    {
        $this->dsn = getenv('REDIS_SERVER') ?: 'localhost:6379';
    }

    public function testNew(): void
    {
        // @see https://symfony.com/doc/current/components/cache/adapters/redis_adapter.html
        $dsn = 'redis://localhost:6379';
        $options = ['timeout' => 10];
        $module = new QueryRepositoryModule();
        $module->override(new StorageRedisDsnModule($dsn, $options));
        $injector = (new Injector($module, __DIR__ . '/tmp'));
        $redisAdapter = $injector->getInstance(TagAwareAdapterInterface::class, ResourceObjectPool::class);
        $this->assertInstanceOf(TagAwareAdapter::class, $redisAdapter);
        $resourceStorage = $injector->getInstance(ResourceStorageInterface::class);
        $this->assertInstanceOf(ResourceStorageInterface::class, $resourceStorage);
    }

    public function testEveryKeyIsSavedWithALifetime(): void
    {
        $redis = $this->redis();
        $redis->del($redis->keys('*lifetime-probe*'));
        $pool = $this->pool();

        $this->assertTrue($pool->save($pool->getItem('lifetime-probe-entry')->set('value')->tag(['lifetime-probe-tag'])));

        $ttls = [];
        foreach ($redis->keys('*lifetime-probe*') as $key) {
            $ttls[(string) $key] = $redis->ttl($key);
        }

        $this->assertCount(2, $ttls, 'the entry and its tag version');
        foreach ($ttls as $key => $ttl) {
            $this->assertGreaterThan(0, $ttl, sprintf('%s has no lifetime: a volatile-* Redis never evicts it', $key));
        }

        $this->assertEqualsWithDelta(8_640_000, $redis->ttl('lifetime-probe-entry'), 5, 'an entry saved without a lifetime');
        $this->assertEqualsWithDelta(31_536_000, $redis->ttl("lifetime-probe-tag\1tags\1"), 5);
    }

    public function testEntriesAndTagsShareOneConnection(): void
    {
        $redis = $this->redis();
        $connections = static fn (): int => (int) $redis->info('stats')['total_connections_received'];
        $before = $connections();
        $pool = $this->pool();

        $pool->save($pool->getItem('connection-probe')->set('value')->tag(['connection-probe-tag']));
        $this->assertTrue($pool->getItem('connection-probe')->isHit());

        $this->assertSame(1, $connections() - $before);
    }

    public function testAProdContextKeepsEntriesAndTagsOnRedis(): void
    {
        $redis = $this->redis();
        $redis->del($redis->keys('*prod-probe*'));
        $app = new QueryRepositoryModule();
        $app->override(new StorageRedisDsnModule('redis://localhost:6379'));
        $pool = (new Injector(new ProdQueryRepositoryModule($app), __DIR__ . '/tmp'))->getInstance(TagAwareAdapterInterface::class, ResourceObjectPool::class);

        $this->assertTrue($pool->save($pool->getItem('prod-probe-entry')->set('value')->tag(['prod-probe-tag'])));

        $this->assertCount(2, $redis->keys('*prod-probe*'), 'the entry and its tag version');
    }

    private function pool(): TagAwareAdapterInterface
    {
        $module = new QueryRepositoryModule();
        $module->override(new StorageRedisDsnModule('redis://localhost:6379'));

        return (new Injector($module, __DIR__ . '/tmp'))->getInstance(TagAwareAdapterInterface::class, ResourceObjectPool::class);
    }

    private function redis(): Redis
    {
        $redis = new Redis();
        $redis->connect('localhost', 6379);

        return $redis;
    }
}
