<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\QueryRepository\Internal\CacheFailure;
use BEAR\QueryRepository\Internal\CacheIdentityFactory;
use BEAR\QueryRepository\Internal\CacheLogScope;
use BEAR\QueryRepository\Internal\ConditionalRequest;
use BEAR\QueryRepository\Internal\GlobalServerContext;
use BEAR\QueryRepository\Internal\ResourceStorage;
use BEAR\QueryRepository\Log\Context\CacheErrorContext;
use BEAR\QueryRepository\Log\Context\CacheHitContext;
use BEAR\QueryRepository\Log\Context\CacheMissContext;
use BEAR\QueryRepository\Log\Context\ConditionalRequestContext;
use BEAR\Resource\Uri;
use BEAR\Sunday\Provide\Transfer\ConditionalResponse;
use FakeVendor\HelloWorld\Resource\Page\Index;
use LogicException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;

use function assert;
use function restore_error_handler;
use function set_error_handler;

use const E_USER_WARNING;

class ConditionalRequestTest extends TestCase
{
    private ResourceStorage $storage;
    private RecordingSemanticLogger $logger;
    private Uri $uri;
    private string $live;

    protected function setUp(): void
    {
        $this->storage = ResourceStorageTest::getResourceStorageInstance(
            roPool: new TagAwareAdapter(new ArrayAdapter()),
        );
        $this->logger = new RecordingSemanticLogger();
        $this->uri = new Uri('page://self/conditional');
        $ro = new Index();
        $ro->uri = $this->uri;
        $ro->body = [];
        $ro->headers[Header::ETAG] = '"live"';
        $this->storage->saveValue($ro, 10);
        $this->live = $ro->headers[Header::ETAG];
    }

    public function testUnscopedAnswerPreservesThePresentedValidator(): void
    {
        $validator = '"stale", W/' . $this->live;
        $this->assertTrue((new ConditionalRequest($this->storage, new CacheLogScope($this->logger), new CacheFailure($this->logger), new ConditionalResponse()))->isNotModified($validator, [], 'GET'));
        $this->assertFalse((new ConditionalRequest($this->storage, new CacheLogScope($this->logger), new CacheFailure($this->logger), new ConditionalResponse()))->isNotModified('*', [], 'GET'));
        $open = $this->logger->opens[0];
        assert($open instanceof ConditionalRequestContext);
        $this->assertSame($validator, $open->ifNoneMatch);
        $this->assertInstanceOf(CacheHitContext::class, $this->logger->closes[0]);
        $this->assertInstanceOf(CacheMissContext::class, $this->logger->closes[1]);
        $this->assertSame([], $this->logger->events);
    }

    public function testAnEtagWithAPsr6ReservedCharacterIsAnswered(): void
    {
        $ro = new Index();
        $ro->uri = new Uri('page://self/base64');
        $ro->body = [];
        $ro->headers[Header::ETAG] = '"a/b+c="';
        $this->storage->saveValue($ro, 10);

        $this->assertTrue((new ConditionalRequest($this->storage, new CacheLogScope($this->logger), new CacheFailure($this->logger), new ConditionalResponse()))->isNotModified($ro->headers[Header::ETAG], [], 'GET'));
    }

    public function testABareEtagThatAlreadyNamesItsEntryIsAnswered(): void
    {
        $ro = new Index();
        $ro->uri = new Uri('page://self/bare');
        $ro->body = [];
        $ro->headers[Header::ETAG] = (new CacheIdentityFactory(new GlobalServerContext()))->locator($ro->uri) . '.abc';
        $this->storage->saveValue($ro, 10);

        $this->assertTrue((new ConditionalRequest($this->storage, new CacheLogScope($this->logger), new CacheFailure($this->logger), new ConditionalResponse()))->isNotModified($ro->headers[Header::ETAG], [], 'GET'));
    }

    public function testScopedAnswerRejectsAnotherResource(): void
    {
        $this->assertTrue((new ConditionalRequest($this->storage, new CacheLogScope($this->logger), new CacheFailure($this->logger), new ConditionalResponse()))->isNotModifiedFor($this->uri, 'W/' . $this->live, 'GET'));
        $this->assertFalse((new ConditionalRequest($this->storage, new CacheLogScope($this->logger), new CacheFailure($this->logger), new ConditionalResponse()))->isNotModifiedFor(new Uri('page://self/other'), $this->live, 'GET'));
        $this->assertInstanceOf(CacheHitContext::class, $this->logger->closes[0]);
        $this->assertInstanceOf(CacheMissContext::class, $this->logger->closes[1]);
    }

    public function testFailureClosesBeforeWarningAndUsesTheSelectedUri(): void
    {
        $storage = ResourceStorageTest::getResourceStorageInstance(roPool: new TagAwareAdapter(new FakeErrorCache()));
        foreach ([null, $this->uri] as $uri) {
            $logger = new RecordingSemanticLogger();
            $warnings = [];
            set_error_handler(function (int $errno, string $message) use ($logger, &$warnings): bool {
                $this->assertSame(E_USER_WARNING, $errno);
                $this->assertCount(1, $logger->events);
                $this->assertCount(1, $logger->closes);
                $warnings[] = $message;

                return true;
            });
            try {
                $server = ['REQUEST_URI' => '/original'];
                $hit = $uri === null
                    ? (new ConditionalRequest($storage, new CacheLogScope($logger), new CacheFailure($logger), new ConditionalResponse()))->isNotModified($this->live, $server, 'GET')
                    : (new ConditionalRequest($storage, new CacheLogScope($logger), new CacheFailure($logger), new ConditionalResponse()))->isNotModifiedFor($uri, $this->live, 'GET');
            } finally {
                restore_error_handler();
            }

            $this->assertFalse($hit);
            $this->assertCount(1, $warnings);
            $this->assertStringStartsWith('RuntimeException: cache server down in ', $warnings[0]);
            $error = $logger->events[0];
            assert($error instanceof CacheErrorContext);
            $this->assertSame($uri !== null ? (string) $uri : '/original', $error->uri);
            $this->assertSame('read', $error->operation);
            $miss = $logger->closes[0];
            assert($miss instanceof CacheMissContext);
            $this->assertSame('etag', $miss->layer);
        }
    }

    public function testAnUnexpectedThrowableClosesTheScopeAndPropagates(): void
    {
        $storage = $this->createStub(ResourceStorageInterface::class);
        $storage->method('validatedEntry')->willThrowException(new LogicException('unexpected'));
        try {
            (new ConditionalRequest($storage, new CacheLogScope($this->logger), new CacheFailure($this->logger), new ConditionalResponse()))->isNotModifiedFor($this->uri, $this->live, 'GET');
            $this->fail('the throwable propagates');
        } catch (LogicException) {
        }

        $this->assertCount(1, $this->logger->opens);
        $this->assertCount(1, $this->logger->closes);
        $this->assertInstanceOf(CacheMissContext::class, $this->logger->closes[0]);
        $this->assertSame([], $this->logger->events);
    }
}
