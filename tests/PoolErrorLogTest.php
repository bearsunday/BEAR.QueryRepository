<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\QueryRepository\Log\Context\GetContext;
use BEAR\QueryRepository\Log\PoolErrorLogger;
use BEAR\RepositoryModule\Annotation\CacheLog;
use BEAR\Resource\ResourceInterface;
use Koriym\SemanticLogger\SemanticLogger;
use Koriym\SemanticLogger\SemanticLoggerInterface;
use PHPUnit\Framework\TestCase;
use Ray\Di\Injector;
use RuntimeException;

use function json_decode;

use const JSON_THROW_ON_ERROR;

/**
 * A store that cannot be reached, and what the log says about it
 *
 * `symfony/cache` adapters answer a read as a miss and a write as `false` rather than throwing,
 * so the `catch` that produces `cache_error` never runs: without the adapter's own report a dead
 * store is indistinguishable from a cold one. The pools are given the cache log so it is.
 *
 * A closed port on localhost is the cheapest real version of this: connection refused, no
 * timeout, no service to install.
 */
class PoolErrorLogTest extends TestCase
{
    use SemanticLogTreeTrait;

    private ResourceInterface $resource;
    private SemanticLoggerInterface $logger;

    protected function setUp(): void
    {
        $module = ModuleFactory::getInstance('FakeVendor\HelloWorld');
        $module->override(new StorageRedisDsnModule('redis://127.0.0.1:1'));
        $injector = new Injector($module, __DIR__ . '/tmp');
        $this->resource = $injector->getInstance(ResourceInterface::class);
        $this->logger = $injector->getInstance(SemanticLoggerInterface::class, CacheLog::class);

        parent::setUp();
    }

    public function testTheRequestIsServedAndTheStoreIsNamedAsWhatFailed(): void
    {
        $ro = $this->resource->get('app://self/value');

        $this->assertSame(200, $ro->code, 'a cache that cannot be reached costs latency, not the response');

        $tree = $this->flushAndValidate($this->logger);
        $types = self::collectTypes($tree);

        $this->assertContains('pool_error', $types, 'the store refused and the log has to say so');
        // The read is what a request hits first, and it is the half that has no other signal:
        // a write at least reports saved: false.
        $this->assertStringContainsString('"operation":"read"', (string) self::eventContextJsonOf($tree, 'pool_error'));
        $this->assertStringContainsString('"key":"ro-', (string) self::eventContextJsonOf($tree, 'pool_error'), 'the entry the read was for');
    }

    public function testTheBackendsOwnMessageIsCarried(): void
    {
        $this->resource->get('app://self/value');

        $context = (string) self::eventContextJsonOf($this->flushAndValidate($this->logger), 'pool_error');

        // The wording is the backend's own and differs by OS and client ("Connection refused"
        // on POSIX, "actively refused" on Windows): what the log owes is a non-empty message.
        $this->assertStringNotContainsString('"error":""', $context);
        $this->assertStringNotContainsString('"exceptionClass":"unknown"', $context, 'the throwable the adapter caught');
    }

    public function testAMissIsStillRecordedSoTheReadPathIsNotSilent(): void
    {
        // The miss is not a lie - there is no entry - but on its own it reads as cold. The pair is
        // the diagnosis: a miss beside a pool_error is a store that is down.
        $this->resource->get('app://self/value');

        $types = self::collectTypes($this->flushAndValidate($this->logger));

        $this->assertContains('cache_miss', $types);
        $this->assertContains('pool_error', $types);
    }

    public function testOnlyFailuresAreRecordedAndUnrecognizedWordingIsUnknown(): void
    {
        $logger = new SemanticLogger();
        $poolLogger = new PoolErrorLogger($logger);
        $openId = $logger->open(new GetContext('app://self/value'));
        $poolLogger->info('everything is fine');           // not a failure level: must not be recorded
        $poolLogger->error('something happened');          // a failure with no operation word in it
        $logger->close(new GetContext('app://self/value'), $openId);

        $tree = $this->flushAndValidate($logger);

        $this->assertSame(['get', 'pool_error', 'get'], self::collectTypes($tree));
        $this->assertStringContainsString('"operation":"unknown"', (string) self::eventContextJsonOf($tree, 'pool_error'));
    }

    public function testABatchReadNamesEveryKey(): void
    {
        $this->assertSame('a, b', $this->loggedKey(['keys' => ['a', 'b']]));
    }

    public function testControlCharactersInAKeyAreEscaped(): void
    {
        $this->assertSame('%00tags%00ro-x', $this->loggedKey(['keys' => ["\0tags\0ro-x"]]));
    }

    public function testAKeyThatIsNotAStringIsLoggedEmpty(): void
    {
        $this->assertSame('', $this->loggedKey(['key' => 42]));
    }

    /** @param array<string, mixed> $context */
    private function loggedKey(array $context): mixed
    {
        $logger = new SemanticLogger();
        $openId = $logger->open(new GetContext('app://self/value'));
        (new PoolErrorLogger($logger))->warning('Failed to fetch items: refused', $context + ['exception' => new RuntimeException('refused')]);
        $logger->close(new GetContext('app://self/value'), $openId);

        $event = json_decode((string) self::eventContextJsonOf($this->flushAndValidate($logger), 'pool_error'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($event);

        return $event['key'] ?? null;
    }
}
