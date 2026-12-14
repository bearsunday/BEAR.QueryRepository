<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\QueryRepository\Exception\AppSurrogateKeyNotBound;
use BEAR\QueryRepository\Exception\CacheStoreException;
use BEAR\RepositoryModule\Annotation\CacheLog;
use BEAR\RepositoryModule\Annotation\Purge;
use BEAR\RepositoryModule\Annotation\PurgeAll;
use BEAR\RepositoryModule\Annotation\Refresh;
use BEAR\Resource\ResourceInterface;
use BEAR\Resource\Uri;
use FakeVendor\HelloWorld\Resource\App\CacheableSiteSetting;
use FakeVendor\HelloWorld\Resource\App\SiteSetting;
use FakeVendor\HelloWorld\Resource\App\TagPage;
use Koriym\SemanticLogger\SemanticLoggerInterface;
use Override;
use PHPUnit\Framework\TestCase;
use Ray\Di\AbstractModule;
use Ray\Di\Injector;

use function assert;
use function is_array;
use function json_decode;

use const JSON_THROW_ON_ERROR;

class PurgeAllTest extends TestCase
{
    use SemanticLogTreeTrait;

    private const string KEY = 'app-key';
    private const array STORED = ['app://self/tag-page?id=a', 'app://self/tag-page?id=b', 'app://self/tag-page?id=c', 'page://self/dep/level-one'];

    private ResourceInterface $resource;
    private ResourceStorageInterface $storage;
    private SemanticLoggerInterface $logger;
    private FakeCountingPurger $purger;

    protected function setUp(): void
    {
        TagPage::$version = 1;
        SiteSetting::$writes = 0;
        CacheableSiteSetting::$version = 1;
        $this->purger = new FakeCountingPurger();

        parent::setUp();
    }

    public function testWithoutTheApplicationKeyTheWriteThrowsBeforeItRuns(): void
    {
        $this->boot(false, $this->purger);
        try {
            $this->resource->put('app://self/site-setting');
            $this->fail('the write ran without the application key');
        } catch (AppSurrogateKeyNotBound $e) {
            $this->assertStringContainsString('SiteSetting::onPut', $e->method);
        }

        $this->assertSame(0, SiteSetting::$writes);
    }

    public function testAWriteOnAClassThatStoresNothingInvalidatesEveryEntry(): void
    {
        $this->boot(true, $this->purger);
        $this->seed();

        $this->resource->put('app://self/site-setting');

        foreach (self::STORED as $uri) {
            $this->assertFalse($this->isStored($uri), $uri);
        }

        $this->assertSame([self::KEY], $this->purger->tags, 'the CDN is purged by the key');
        $tree = $this->flushAndValidate($this->logger);
        $this->assertSame([['class' => PurgeAll::class]], $this->annotationsOf($tree));
        $this->assertSame([[self::KEY]], $this->invalidatedTags($tree));
        $this->assertStringContainsString('"code":200', (string) self::closeContextJsonOf($tree, 'command_result'));
    }

    public function testAWriteThatAnswers400InvalidatesNothing(): void
    {
        $this->boot(true, $this->purger);
        $this->seed();

        $this->resource->delete('app://self/site-setting');

        $this->assertSame(1, SiteSetting::$writes);
        foreach (self::STORED as $uri) {
            $this->assertTrue($this->isStored($uri), $uri);
        }

        $this->assertSame([], $this->purger->tags);
    }

    /** The key goes before the write reads its own URI and each #[Refresh] URI again, so what they store stays */
    public function testACacheableWriteStoresItsOwnUriAndRefreshesAfterTheKey(): void
    {
        $this->boot(true, $this->purger);
        $this->seed();
        $this->resource->get('app://self/cacheable-site-setting');

        $this->resource->put('app://self/cacheable-site-setting');

        $this->assertTrue($this->isStored('app://self/cacheable-site-setting'), 'its own URI is read again');
        $this->assertSame(['version' => 2], $this->resource->get('app://self/cacheable-site-setting')->body);
        $this->assertTrue($this->isStored('app://self/tag-page?id=b'), 'the #[Refresh] URI is read again');
        $this->assertSame(['v' => 'b:1:v2'], $this->resource->get('app://self/tag-page', ['id' => 'b'])->body);
        foreach (['app://self/tag-page?id=a', 'app://self/tag-page?id=c', 'page://self/dep/level-one'] as $uri) {
            $this->assertFalse($this->isStored($uri), $uri);
        }
    }

    public function testPurgeAndRefreshRunWithTheKey(): void
    {
        $this->boot(true, $this->purger);
        $this->seed();
        $this->logger->flush();

        $this->resource->patch('app://self/site-setting');

        $this->assertTrue($this->isStored('app://self/tag-page?id=b'), 'the #[Refresh] URI is read again');
        foreach (['app://self/tag-page?id=a', 'app://self/tag-page?id=c', 'page://self/dep/level-one'] as $uri) {
            $this->assertFalse($this->isStored($uri), $uri);
        }

        $tree = $this->flushAndValidate($this->logger);
        $this->assertSame([
            ['class' => Purge::class, 'uri' => 'app://self/tag-page?id=a'],
            ['class' => PurgeAll::class],
            ['class' => Refresh::class, 'uri' => 'app://self/tag-page?id=b'],
        ], $this->annotationsOf($tree));
        $this->assertSame([
            ['_tag-page_id=a', 'grp-_tag-page_id=a'],
            ['_tag-page_id=b', 'grp-_tag-page_id=b'],
            [self::KEY],
        ], $this->invalidatedTags($tree), 'each URI the annotations name, then the key');
    }

    /** A failed CDN purge of the key stops neither the reads nor the rest: it is thrown after them */
    public function testAFailedCdnPurgeOfTheKeyIsThrownAfterTheRefresh(): void
    {
        $this->boot(true, new class implements PurgerInterface {
            #[Override]
            public function __invoke(string $tag): void
            {
                if ($tag === 'app-key') {
                    throw new FakeCdnPurgeFailed('purge failed: ' . $tag);
                }
            }
        });
        $this->seed();

        try {
            $this->resource->patch('app://self/site-setting');
            $this->fail('the failed CDN purge was not thrown');
        } catch (CacheStoreException $e) {
            $this->assertInstanceOf(FakeCdnPurgeFailed::class, $e->getPrevious());
            $this->assertSame('purge failed: ' . self::KEY, $e->getPrevious()->getMessage());
        }

        $this->assertFalse($this->isStored('app://self/tag-page?id=c'), 'the local pool is invalidated first');
        $this->assertTrue($this->isStored('app://self/tag-page?id=b'), 'the #[Refresh] URI is read again before the throw');
        $this->assertSame(['v' => 'b:1:v2'], $this->resource->get('app://self/tag-page', ['id' => 'b'])->body);
    }

    private function boot(bool $withKey, PurgerInterface $purger): void
    {
        $module = ModuleFactory::getInstance('FakeVendor\HelloWorld');
        $module->override(new class ($purger, $withKey ? self::KEY : null) extends AbstractModule {
            public function __construct(private readonly PurgerInterface $purger, private readonly string|null $key)
            {
                parent::__construct();
            }

            #[Override]
            protected function configure(): void
            {
                $this->bind(PurgerInterface::class)->toInstance($this->purger);
                if ($this->key !== null) {
                    $this->install(new AppSurrogateKeyModule($this->key));
                }
            }
        });
        $injector = new Injector($module, __DIR__ . '/tmp');
        $this->resource = $injector->getInstance(ResourceInterface::class);
        $this->storage = $injector->getInstance(ResourceStorageInterface::class);
        $this->logger = $injector->getInstance(SemanticLoggerInterface::class, CacheLog::class);
    }

    private function seed(): void
    {
        foreach (self::STORED as $uri) {
            $this->resource->get($uri);
            $this->assertTrue($this->isStored($uri), "precondition: {$uri} is stored");
        }

        $this->purger->reset();
    }

    private function isStored(string $uri): bool
    {
        return $this->storage->get(new Uri($uri)) !== null;
    }

    /** @param array<string, mixed> $tree */
    private function annotationsOf(array $tree): mixed
    {
        $command = self::contextJsonOf($tree, 'command');
        $this->assertNotNull($command, 'the write opens a command scope');

        return $this->decode($command)['annotations'];
    }

    /**
     * @param array<string, mixed> $tree
     *
     * @return list<mixed>
     */
    private function invalidatedTags(array $tree): array
    {
        $tags = [];
        foreach (self::eventContextsJsonOf($tree, 'invalidate') as $context) {
            $tags[] = $this->decode($context)['tags'];
        }

        return $tags;
    }

    /** @return array<mixed> */
    private function decode(string $json): array
    {
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        assert(is_array($decoded));

        return $decoded;
    }
}
