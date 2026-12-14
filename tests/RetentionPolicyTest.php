<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\QueryRepository\Log\Context\CacheErrorContext;
use BEAR\QueryRepository\Log\Context\CacheHitContext;
use BEAR\QueryRepository\Log\Context\CacheMissContext;
use BEAR\QueryRepository\Log\Context\CommandContext;
use BEAR\QueryRepository\Log\Context\CommandResultContext;
use BEAR\QueryRepository\Log\Context\DependencyNotReadContext;
use BEAR\QueryRepository\Log\Context\GetContext;
use BEAR\QueryRepository\Log\Context\InvalidateContext;
use BEAR\QueryRepository\Log\Context\ManualPurgeContext;
use BEAR\QueryRepository\Log\Context\ManualPurgeResultContext;
use BEAR\QueryRepository\Log\Context\PreWriteCleanupContext;
use BEAR\QueryRepository\Log\Context\PutSkippedContext;
use BEAR\QueryRepository\Log\Context\SaveValueContext;
use BEAR\QueryRepository\Log\KeepMutationsAndFailures;
use BEAR\QueryRepository\Log\TopLevelLogger;
use Koriym\SemanticLogger\CloseEntry;
use Koriym\SemanticLogger\LogJson;
use Koriym\SemanticLogger\SemanticLoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * What production keeps, and what it is right to throw away
 *
 * The measured content of a healthy read is zero: every entry says the cache did what it was
 * told. Keeping it would trade the whole benefit of recording for volume, so the policy has to
 * be exact about the line - especially the one case that looks like an invalidation and is not.
 */
class RetentionPolicyTest extends TestCase
{
    private KeepMutationsAndFailures $policy;
    private SemanticLoggerInterface $logger;

    protected function setUp(): void
    {
        $this->policy = new KeepMutationsAndFailures();
        $this->logger = new TopLevelLogger();
    }

    public function testAHealthyReadIsDropped(): void
    {
        $open = $this->logger->open(new GetContext('page://self/html/blog-posting'));
        $this->logger->close(new CacheHitContext('view'), $open);

        $this->assertFalse($this->policy->keeps($this->logger->flush()));
    }

    public function testAColdReadIsDroppedEvenThoughItStores(): void
    {
        // The volume decision: after a deploy every request is this shape. Its tags and TTL are
        // reachable by sampling; keeping all of them would cost the most when load is highest.
        $open = $this->logger->open(new GetContext('page://self/html/blog-posting'));
        $this->logger->event(new SaveValueContext('page://self/html/blog-posting', ['_tag_'], 60, true));
        $this->logger->close(new CacheMissContext('view'), $open);

        $this->assertFalse($this->policy->keeps($this->logger->flush()));
    }

    public function testAReadThatReplacesAnEntryIsDropped(): void
    {
        $open = $this->logger->open(new GetContext('page://self/html/blog-posting'));
        $this->logger->event(new PreWriteCleanupContext('page://self/html/blog-posting'));
        $this->logger->event($this->invalidate('purged'));
        $this->logger->event(new SaveValueContext('page://self/html/blog-posting', ['_tag_'], 60, true));
        $this->logger->close(new CacheMissContext('view'), $open);

        $log = $this->logger->flush();
        $this->assertFalse($this->policy->keeps($log), 'a marker-preceded invalidate is pre-write cleanup, not an invalidation');
    }

    public function testAReplacingReadIsStillDroppedWhenAnEmbeddedReadSitsBetweenCleanupAndInvalidate(): void
    {
        // Same marker-preceded shape as above, but with a donut's embedded read recorded as a
        // nested open between the two events: adjacency must be judged among sibling events only,
        // the way it always was in the old shape's separate `events` list, not among every child.
        $open = $this->logger->open(new GetContext('page://self/html/blog-posting'));
        $this->logger->event(new PreWriteCleanupContext('page://self/html/blog-posting'));
        $embedded = $this->logger->open(new GetContext('app://self/author/1'));
        $this->logger->close(new CacheHitContext('view'), $embedded);
        $this->logger->event($this->invalidate('purged'));
        $this->logger->event(new SaveValueContext('page://self/html/blog-posting', ['_tag_'], 60, true));
        $this->logger->close(new CacheMissContext('view'), $open);

        $log = $this->logger->flush();
        $this->assertFalse(
            $this->policy->keeps($log),
            'the embedded open must not break adjacency: this invalidate is still pre-write cleanup',
        );
    }

    public function testARealInvalidationIsKept(): void
    {
        // The same event without the marker: something was actually busted
        $this->logger->event($this->invalidate('purged'));

        $this->assertTrue($this->policy->keeps($this->logger->flush()));
    }

    public function testACommandIsKept(): void
    {
        $open = $this->logger->open(new CommandContext('onPut', []));
        $this->logger->close(new CommandResultContext(200), $open);

        $this->assertTrue($this->policy->keeps($this->logger->flush()));
    }

    public function testAManualPurgeIsKept(): void
    {
        $open = $this->logger->open(new ManualPurgeContext('page://self/html/comment'));
        $this->logger->close(new ManualPurgeResultContext(true), $open);

        $this->assertTrue($this->policy->keeps($this->logger->flush()));
    }

    public function testARefusedWriteIsKeptBecauseNothingElseRecordsIt(): void
    {
        // saved: false is the whole record - put()'s return value is discarded by the interceptor
        $open = $this->logger->open(new GetContext('page://self/html/blog-posting'));
        $this->logger->event(new SaveValueContext('page://self/html/blog-posting', ['_tag_'], 60, false));
        $this->logger->close(new CacheMissContext('view'), $open);

        $this->assertTrue($this->policy->keeps($this->logger->flush()));
    }

    public function testAFailedCdnPurgeIsKeptEvenWhenTheInvalidationWasOnlyCleanup(): void
    {
        // Marker-preceded, so the invalidation itself is not why this is kept: the CDN outcome is
        $open = $this->logger->open(new GetContext('page://self/html/blog-posting'));
        $this->logger->event(new PreWriteCleanupContext('page://self/html/blog-posting'));
        $this->logger->event($this->invalidate('failed'));
        $this->logger->close(new CacheMissContext('view'), $open);

        $this->assertTrue($this->policy->keeps($this->logger->flush()));
    }

    public function testAFailedPoolInvalidationIsKeptEvenWhenTheInvalidationWasOnlyCleanup(): void
    {
        $open = $this->logger->open(new GetContext('page://self/html/blog-posting'));
        $this->logger->event(new PreWriteCleanupContext('page://self/html/blog-posting'));
        $this->logger->event(new InvalidateContext(['_tag_'], false, 'skipped', 0.1));
        $this->logger->close(new CacheMissContext('view'), $open);

        $this->assertTrue($this->policy->keeps($this->logger->flush()));
    }

    public function testAReadOutageIsDroppedAndAnAbortedWriteIsKept(): void
    {
        // A pool that is down is an availability event: its own monitoring saw it first, and this
        // evidence repeats on every request, so keeping it would flood the collector during the
        // very incident it would explain. The write side is not the same thing - a store or an
        // invalidation was abandoned, and nothing else records that.
        $open = $this->logger->open(new GetContext('page://self/html/blog-posting'));
        $this->logger->event(new CacheErrorContext('page://self/html/blog-posting', 'read', 'cache server down', 'RuntimeException'));
        $this->logger->close(new CacheMissContext('view'), $open);
        $this->assertFalse($this->policy->keeps($this->logger->flush()));

        $open = $this->logger->open(new GetContext('page://self/html/blog-posting'));
        $this->logger->event(new CacheErrorContext('page://self/html/blog-posting', 'write', 'cache server down', 'RuntimeException'));
        $this->logger->close(new CacheMissContext('view'), $open);
        $this->assertTrue($this->policy->keeps($this->logger->flush()));
    }

    public function testAResponseLeftUnstoredByADependencyThatCannotBeReadIsKept(): void
    {
        // A declaration the application can fix, sent with no-store on every request until it does; the response is a 200 and nothing else records it
        $open = $this->logger->open(new GetContext('page://self/html/blog-posting'));
        $this->logger->event(new DependencyNotReadContext('page://self/html/blog-posting', 'app://self/article?ulid=1', 'RuntimeException: no signed-in user'));
        $this->logger->event(new PutSkippedContext('page://self/html/blog-posting', 'unstorable'));
        $this->logger->close(new CacheMissContext('view'), $open);

        $this->assertTrue($this->policy->keeps($this->logger->flush()));
    }

    public function testNoSkipReasonIsAnIncidentOfItsOwn(): void
    {
        // Every skip reason records a store that was never attempted because a rule forbade it:
        // a response code the path will not cache (`#[Cacheable]` skips any non-200, donut 4xx up),
        // a validator already set, a page served from its template, an unstorable or expired response.
        // Decisions, not runtime failures.
        foreach (['error-code', 'not-cacheable', 'etag-present', 'unstorable', 'expired'] as $reason) {
            $open = $this->logger->open(new GetContext('page://self/html/blog-posting'));
            $this->logger->event(new PutSkippedContext('page://self/html/blog-posting', $reason, $reason === 'error-code' ? 400 : null));
            $this->logger->close(new CacheMissContext('view'), $open);

            $this->assertFalse($this->policy->keeps($this->logger->flush()), $reason . ' is not an incident');
        }
    }

    public function testAFailedOutcomeIsFoundWhereTheRootKeepsItAsARecord(): void
    {
        // A `close` is one entry on a scope, but a root record carrying `openId` when its
        // open is not in this log (LogTreeBuilder splices it into the root `log`), so a
        // policy that assumes the scope shape reads nothing
        $close = new CloseEntry('manual_store_result_1', 'manual_store_result', 'https://example.com/s.json', ['result' => 'failed'], 'no_such_open');

        $this->assertTrue($this->policy->keeps(new LogJson('', [$close])));
    }

    public function testSamplingKeepsAnOtherwiseDroppedSession(): void
    {
        $open = $this->logger->open(new GetContext('page://self/html/blog-posting'));
        $this->logger->close(new CacheHitContext('view'), $open);
        $log = $this->logger->flush();

        $this->assertFalse((new KeepMutationsAndFailures())->keeps($log));
        $this->assertTrue((new KeepMutationsAndFailures(1))->keeps($log), 'rate 1 keeps every session');
    }

    public function testAnEmptySessionIsDropped(): void
    {
        $this->assertFalse($this->policy->keeps(new LogJson('', [])));
    }

    /** @param 'failed'|'purged'|'skipped' $cdnStatus */
    private function invalidate(string $cdnStatus): InvalidateContext
    {
        return new InvalidateContext(['_tag_'], true, $cdnStatus, 0.1);
    }
}
