<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\QueryRepository\Internal\CacheFailure;
use BEAR\QueryRepository\Internal\CacheIdentityFactory;
use BEAR\QueryRepository\Internal\CacheLogScope;
use BEAR\QueryRepository\Internal\ConditionalRequest;
use BEAR\QueryRepository\Log\Context\CacheErrorContext;
use BEAR\QueryRepository\Log\Context\CacheHitContext;
use BEAR\QueryRepository\Log\Context\CacheMissContext;
use BEAR\QueryRepository\Log\Context\ConditionalRequestContext;
use BEAR\Resource\ResourceInterface;
use BEAR\Resource\Uri;
use BEAR\Sunday\Provide\Transfer\ConditionalResponse;
use FakeVendor\HelloWorld\Resource\Page\Index;
use Koriym\SemanticLogger\NullSemanticLogger;
use LogicException;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ray\Di\Injector;
use Ray\Di\InjectorInterface;
use RuntimeException;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Cache\CacheItem;

use function assert;
use function restore_error_handler;
use function set_error_handler;
use function strtolower;

use const E_USER_WARNING;

class HttpCacheTest extends TestCase
{
    private InjectorInterface $injector;

    protected function setUp(): void
    {
        $this->injector = new Injector(ModuleFactory::getInstance('FakeVendor\HelloWorld'), __DIR__ . '/tmp');
    }

    public function testisNotModifiedFale(): CliHttpCache
    {
        $storage = ResourceStorageTest::getResourceStorageInstance();
        $httpCache = new CliHttpCache(new ConditionalRequest($storage, new CacheLogScope(new NullSemanticLogger()), new CacheFailure(new NullSemanticLogger()), new ConditionalResponse()));
        $server = [];
        $this->assertFalse($httpCache->isNotModified($server));

        return $httpCache;
    }

    public function testisNotModifiedTrue(): CliHttpCache
    {
        $resource = (new Injector(ModuleFactory::getInstance('FakeVendor\HelloWorld')))->getInstance(ResourceInterface::class);
        $user = $resource->get('app://self/user', ['id' => 1]);
        $storage = ResourceStorageTest::getResourceStorageInstance();
        $storage->saveValue($user, 10);
        $httpCache = new CliHttpCache(new ConditionalRequest($storage, new CacheLogScope(new NullSemanticLogger()), new CacheFailure(new NullSemanticLogger()), new ConditionalResponse()));
        $server = ['HTTP_IF_NONE_MATCH' => $user->headers[Header::ETAG]];
        $this->assertTrue($httpCache->isNotModified($server));

        return $httpCache;
    }

    /** @depends testisNotModifiedTrue */
    public function testCliHttpCacheTransfer(CliHttpCache $httpCache): void
    {
        $this->expectOutputRegex('/\A304 Not Modified/');
        $httpCache->transfer();
    }

    /** @depends testisNotModifiedTrue */
    public function testHeaderSetInCli(): void
    {
        $resource = (new Injector(ModuleFactory::getInstance('FakeVendor\HelloWorld')))->getInstance(ResourceInterface::class);
        $user = $resource->get('app://self/user', ['id' => 1]);
        $storage = ResourceStorageTest::getResourceStorageInstance();
        $storage->saveValue($user, 10);
        $httpCache = new CliHttpCache(new ConditionalRequest($storage, new CacheLogScope(new NullSemanticLogger()), new CacheFailure(new NullSemanticLogger()), new ConditionalResponse()));
        $header = 'IF_NONE_MATCH=' . $user->headers[Header::ETAG];
        $server = [
            'argc' => 4,
            'argv' => [3 => $header],
        ];
        $this->assertTrue($httpCache->isNotModified($server));
    }

    public function testIsNotModifiedForUnderstandsTheCliArgvForm(): void
    {
        $injector = new Injector(ModuleFactory::getInstance('FakeVendor\HelloWorld'), __DIR__ . '/tmp');
        $storage = $injector->getInstance(ResourceStorageInterface::class);
        $ro = new Index();
        $ro->uri = new Uri('page://self/x');
        $ro->body = [];
        $ro->headers[Header::ETAG] = '"abc"';
        $storage->saveValue($ro, 10);
        $etag = $ro->headers[Header::ETAG];
        $httpCache = new CliHttpCache(new ConditionalRequest($storage, new CacheLogScope(new NullSemanticLogger()), new CacheFailure(new NullSemanticLogger()), new ConditionalResponse()));
        $server = [
            'argc' => 4,
            'argv' => ['bootstrap', 'get', 'page://self/x', 'If-None-Match=' . $etag],
        ];

        $this->assertTrue($httpCache->isNotModifiedFor(new Uri('page://self/x'), $server), 'the CLI argv form carries the same validator isNotModified() reads');
        $this->assertFalse($httpCache->isNotModifiedFor(new Uri('page://self/y'), $server), 'another resource\'s live validator is not an answer about this one');
        $this->assertTrue($httpCache->isNotModifiedFor(new Uri('page://self/x'), ['HTTP_IF_NONE_MATCH' => $etag]), 'the HTTP form still matches');
    }

    public function testConditionalRequestAnswerIsRecorded(): void
    {
        $resource = (new Injector(ModuleFactory::getInstance('FakeVendor\HelloWorld')))->getInstance(ResourceInterface::class);
        $user = $resource->get('app://self/user', ['id' => 1]);
        $etag = $user->headers[Header::ETAG];
        $storage = ResourceStorageTest::getResourceStorageInstance();
        $storage->saveValue($user, 10);

        // Both transfer-boundary implementations record the same scope: the validator
        // presented, closed with the pool's answer at layer "etag". A hit is the 304
        // decision - the whole request served without running the resource - which no
        // get scope can ever show.
        foreach ([HttpCache::class, CliHttpCache::class] as $class) {
            $logger = new RecordingSemanticLogger();
            $httpCache = new $class(new ConditionalRequest($storage, new CacheLogScope($logger), new CacheFailure($logger), new ConditionalResponse()));

            $this->assertTrue($httpCache->isNotModified(['HTTP_IF_NONE_MATCH' => $etag]), $class);
            $this->assertFalse($httpCache->isNotModified(['HTTP_IF_NONE_MATCH' => '"stale"']), $class);
            $this->assertFalse($httpCache->isNotModified([]), $class);

            $this->assertCount(2, $logger->opens, $class . ': no validator presents nothing and records nothing');
            $open = $logger->opens[0];
            assert($open instanceof ConditionalRequestContext);
            $this->assertSame($etag, $open->ifNoneMatch, $class);
            $hit = $logger->closes[0];
            assert($hit instanceof CacheHitContext);
            $this->assertSame('etag', $hit->layer, $class);
            $miss = $logger->closes[1];
            assert($miss instanceof CacheMissContext);
            $this->assertSame('etag', $miss->layer, $class);
        }
    }

    public function testAnUnreadablePoolAnswersTheRequestInFull(): void
    {
        // The pool is down: a validator whose entry cannot be read is a validator that does not
        // match, so the request is answered in full rather than failed (issue #190). The scope
        // still closes - an unclosed one would surface as an unclosed_at_flush diagnostic - and
        // records the outage as the established idiom reads it: cache_error + cache_miss.
        $storage = ResourceStorageTest::getResourceStorageInstance(roPool: new TagAwareAdapter(new class extends FakeErrorCache {
            #[Override]
            public function getItem($key): CacheItem
            {
                throw new RuntimeException('cache server down', 0, new LogicException('driver detail'));
            }

            /** @inheritDoc */
            #[Override]
            public function getItems(array $keys = []): iterable
            {
                throw new RuntimeException('cache server down', 0, new LogicException('driver detail'));
            }
        }));
        $etag = '"' . $this->injector->getInstance(CacheIdentityFactory::class)->locator(new Uri('app://self/user?id=1')) . '.any"';

        foreach ([HttpCache::class, CliHttpCache::class] as $class) {
            $logger = new RecordingSemanticLogger();
            $httpCache = new $class(new ConditionalRequest($storage, new CacheLogScope($logger), new CacheFailure($logger), new ConditionalResponse()));

            $warning = null;
            set_error_handler(static function (int $errno, string $message) use (&$warning): bool {
                if ($errno === E_USER_WARNING) {
                    $warning = $message;
                }

                return true;
            });
            try {
                $notModified = $httpCache->isNotModified(['HTTP_IF_NONE_MATCH' => $etag, 'REQUEST_URI' => '/user?id=1']);
            } finally {
                restore_error_handler();
            }

            $this->assertFalse($notModified, $class . ': an unreadable validator cannot match');
            $this->assertStringStartsWith('RuntimeException: cache server down', (string) $warning, $class . ': the warning names the store error, not the wrapper or a deeper cause');
            $this->assertCount(1, $logger->opens, $class);
            $this->assertCount(1, $logger->closes, $class . ': the scope is closed');
        }
    }

    public function testTheScopedAnswerIsRecordedForBothBoundaries(): void
    {
        $resource = (new Injector(ModuleFactory::getInstance('FakeVendor\HelloWorld')))->getInstance(ResourceInterface::class);
        $user = $resource->get('app://self/user', ['id' => 1]);
        $other = $resource->get('app://self/user', ['id' => 2]);
        $storage = ResourceStorageTest::getResourceStorageInstance();
        $storage->saveValue($user, 10);
        $storage->saveValue($other, 10);

        // The scoped question, asked of both transfer boundaries: this validator, for this
        // resource. Another resource's live validator is not an answer about this one.
        foreach ([HttpCache::class, CliHttpCache::class] as $class) {
            $logger = new RecordingSemanticLogger();
            $httpCache = new $class(new ConditionalRequest($storage, new CacheLogScope($logger), new CacheFailure($logger), new ConditionalResponse()));
            $this->assertTrue($httpCache->isNotModifiedFor($user->uri, ['HTTP_IF_NONE_MATCH' => $user->headers[Header::ETAG]]), $class);
            $this->assertFalse($httpCache->isNotModifiedFor($user->uri, ['HTTP_IF_NONE_MATCH' => $other->headers[Header::ETAG]]), $class);
            $this->assertFalse($httpCache->isNotModifiedFor($user->uri, []), $class . ': no validator presents nothing');

            $this->assertCount(2, $logger->opens, $class . ': the header-less request records nothing');
            $hit = $logger->closes[0];
            assert($hit instanceof CacheHitContext);
            $this->assertSame('etag', $hit->layer, $class);
            $this->assertIsFloat($hit->durationMs, $class . ': a close measures its scope');
        }
    }

    public function testTheScopedAnswerDegradesWhenTheLookupThrows(): void
    {
        // The same decision as the unscoped answer, recorded against the URI that was asked for.
        $storage = ResourceStorageTest::getResourceStorageInstance(roPool: new TagAwareAdapter(new FakeErrorCache()));
        $uri = new Uri('app://self/user?id=1');
        $etag = '"' . $this->injector->getInstance(CacheIdentityFactory::class)->locator($uri) . '.any"';

        foreach ([HttpCache::class, CliHttpCache::class] as $class) {
            $logger = new RecordingSemanticLogger();
            $httpCache = new $class(new ConditionalRequest($storage, new CacheLogScope($logger), new CacheFailure($logger), new ConditionalResponse()));

            $warned = false;
            set_error_handler(static function (int $errno) use (&$warned): bool {
                $warned = $warned || $errno === E_USER_WARNING;

                return true;
            });
            try {
                $notModified = $httpCache->isNotModifiedFor($uri, ['HTTP_IF_NONE_MATCH' => $etag]);
            } finally {
                restore_error_handler();
            }

            $this->assertFalse($notModified, $class . ': an unreadable validator cannot match');
            $this->assertTrue($warned, $class . ': the outage reaches the warning channel');
            $this->assertCount(1, $logger->closes, $class . ': the scope is closed');
            $error = $logger->events[0];
            assert($error instanceof CacheErrorContext);
            $this->assertSame('read', $error->operation, $class);
            $this->assertSame('app://self/user?id=1', $error->uri, $class);
        }
    }

    /** @return iterable<string, array{string, bool}> */
    public static function methodProvider(): iterable
    {
        yield 'GET' => ['GET', true];
        yield 'HEAD' => ['HEAD', true];
        yield 'POST' => ['POST', false];
        yield 'PUT' => ['PUT', false];
        yield 'PATCH' => ['PATCH', false];
        yield 'DELETE' => ['DELETE', false];
    }

    /** A 304 to a write skips the resource, so the write is lost */
    #[DataProvider('methodProvider')]
    public function testOnlyASafeMethodIsAnsweredNotModifiedOverHttp(string $method, bool $expected): void
    {
        $resource = (new Injector(ModuleFactory::getInstance('FakeVendor\HelloWorld')))->getInstance(ResourceInterface::class);
        $user = $resource->get('app://self/user', ['id' => 1]);
        $storage = ResourceStorageTest::getResourceStorageInstance();
        $storage->saveValue($user, 10);
        $httpCache = new HttpCache(new ConditionalRequest($storage, new CacheLogScope(new NullSemanticLogger()), new CacheFailure(new NullSemanticLogger()), new ConditionalResponse()));
        $server = ['REQUEST_METHOD' => $method, 'HTTP_IF_NONE_MATCH' => $user->headers[Header::ETAG]];

        $this->assertSame($expected, $httpCache->isNotModified($server));
        $this->assertSame($expected, $httpCache->isNotModifiedFor($user->uri, $server));
    }

    /** The CLI request form carries the method as its first argument */
    #[DataProvider('methodProvider')]
    public function testOnlyASafeMethodIsAnsweredNotModifiedInCli(string $method, bool $expected): void
    {
        $resource = (new Injector(ModuleFactory::getInstance('FakeVendor\HelloWorld')))->getInstance(ResourceInterface::class);
        $user = $resource->get('app://self/user', ['id' => 1]);
        $storage = ResourceStorageTest::getResourceStorageInstance();
        $storage->saveValue($user, 10);
        $httpCache = new CliHttpCache(new ConditionalRequest($storage, new CacheLogScope(new NullSemanticLogger()), new CacheFailure(new NullSemanticLogger()), new ConditionalResponse()));
        $server = [
            'argc' => 4,
            'argv' => ['bootstrap', strtolower($method), 'app://self/user?id=1', 'If-None-Match=' . $user->headers[Header::ETAG]],
        ];

        $this->assertSame($expected, $httpCache->isNotModified($server));
        $this->assertSame($expected, $httpCache->isNotModifiedFor($user->uri, $server));
    }

    public function testAClientChosenUnpoolableTokenIsAMissNotAnError(): void
    {
        // `If-None-Match: "x:y"` names no K, so it never reaches the pool, whose keys reject `:`
        // with an exception a client could turn into a 500. It is a plain miss at both boundaries.
        $storage = ResourceStorageTest::getResourceStorageInstance();
        $uri = new Uri('app://self/user?id=1');

        foreach ([HttpCache::class, CliHttpCache::class] as $class) {
            $logger = new RecordingSemanticLogger();
            $httpCache = new $class(new ConditionalRequest($storage, new CacheLogScope($logger), new CacheFailure($logger), new ConditionalResponse()));

            $this->assertFalse($httpCache->isNotModified(['HTTP_IF_NONE_MATCH' => '"x:y"']), $class);
            $this->assertFalse($httpCache->isNotModifiedFor($uri, ['HTTP_IF_NONE_MATCH' => '"a/b, c"']), $class);
            $this->assertFalse($httpCache->isNotModified(['HTTP_IF_NONE_MATCH' => '*']), $class . ': * is existence semantics, not a key');

            $this->assertCount(0, $logger->events, $class . ': no cache_error - the pool was never asked');
            $this->assertCount(3, $logger->closes, $class . ': each decision closes as an ordinary miss');
        }
    }
}
