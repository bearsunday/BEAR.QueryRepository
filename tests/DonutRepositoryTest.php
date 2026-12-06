<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use ArrayObject;
use BEAR\QueryRepository\Cdn\AkamaiCacheControlHeaderSetter;
use BEAR\QueryRepository\Cdn\FastlyCacheControlHeaderSetter;
use BEAR\QueryRepository\Internal\CacheIdentityFactory;
use BEAR\QueryRepository\Internal\CdnCacheControlHeaderSetter;
use BEAR\QueryRepository\Internal\DonutTemplate;
use BEAR\QueryRepository\Internal\GlobalServerContext;
use BEAR\QueryRepository\Internal\HeaderSetter;
use BEAR\QueryRepository\Internal\QueryRepository;
use BEAR\QueryRepository\Internal\ResourceDonut;
use BEAR\RepositoryModule\Annotation\CacheLog;
use BEAR\RepositoryModule\Annotation\ResourceObjectPool;
use BEAR\Resource\AbstractRequest;
use BEAR\Resource\InvokerInterface;
use BEAR\Resource\RenderInterface;
use BEAR\Resource\Request;
use BEAR\Resource\ResourceInterface;
use BEAR\Resource\ResourceObject;
use BEAR\Resource\Uri;
use FakeVendor\HelloWorld\Resource\Page\Html\ClosureBodyDonut;
use Koriym\SemanticLogger\SemanticLoggerInterface;
use Madapaja\TwigModule\TwigModule;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ray\Di\AbstractModule;
use Ray\Di\Injector;
use ReflectionClass;
use RuntimeException;
use Stringable;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;

use function assert;
use function basename;
use function class_exists;
use function dirname;
use function glob;
use function is_array;
use function is_string;
use function is_subclass_of;
use function time;

class DonutRepositoryTest extends TestCase
{
    use SemanticLogTreeTrait;

    private ResourceInterface $resource;
    private QueryRepositoryInterface $queryRepository;
    private DonutRepositoryInterface $donutRepository;
    private Uri $uri;

    public function setUp(): void
    {
        static $injector;

        if (! $injector) {
            $injector = $this->getInjector();
        }

        assert($injector instanceof Injector);
        $this->resource = $injector->getInstance(ResourceInterface::class);
        $this->donutRepository = $injector->getInstance(DonutRepositoryInterface::class);
        $this->queryRepository = $injector->getInstance(QueryRepositoryInterface::class);
        $uri = 'page://self/html/blog-posting';
        $this->uri = new Uri($uri);

        parent::setUp();
    }

    private function getInjector(PurgerInterface|null $purger = null): Injector
    {
        $namespace = 'FakeVendor\HelloWorld';
        $module = ModuleFactory::getInstance($namespace);
        $module->override(new TwigModule([dirname(__DIR__) . '/tests/Fake/fake-app/var/templates']));
        if ($purger !== null) {
            $module->override(new class ($purger) extends AbstractModule {
                public function __construct(private readonly PurgerInterface $purger)
                {
                }

                #[Override]
                protected function configure(): void
                {
                    $this->bind(PurgerInterface::class)->toInstance($this->purger);
                }
            });
        }

        return new Injector($module, __DIR__ . '/tmp');
    }

    public function testCreateDonut(): void
    {
        $maybeNull = $this->queryRepository->get($this->uri);
        $this->assertNull($maybeNull);
        // assert cache created in query repository
        $blogPosting = $this->resource->get((string) $this->uri);
        $this->donutRepository->putStatic($blogPosting, null, null);
        $state = $this->queryRepository->get($this->uri);
        $this->assertInstanceOf(ResourceState::class, $state);
    }

    /** @depends testCreateDonut */
    public function testCachePurge(): void
    {
        $purgeResult = $this->queryRepository->purge($this->uri);
        $this->assertTrue($purgeResult);
        $maybeNullPurged = $this->queryRepository->get($this->uri);
        $this->assertNull($maybeNullPurged);
    }

    public function testCreatedByDonut(): void
    {
        // Own pools: the assertion is about a page recomposed from its donut, which a page
        // state left behind by another test method would serve instead
        $injector = $this->getInjector();
        $resource = $injector->getInstance(ResourceInterface::class);
        $storage = $injector->getInstance(ResourceStorageInterface::class);
        $logger = $injector->getInstance(SemanticLoggerInterface::class, CacheLog::class);

        // create donut
        $resource->get('page://self/html/blog-posting');
        // delete comment and blog-posting view
        $storage->invalidateTags([(new UriTag(new CacheIdentityFactory(new GlobalServerContext())))(new Uri('page://self/html/comment'))]);
        // create by donut
        $donutRo = $resource->get('page://self/html/blog-posting');
        $this->assertSame(200, $donutRo->code);
        $tree = $this->flushAndValidate($logger);
        $this->assertNotNull(self::eventContextJsonOf($tree, 'refresh_donut'), 'the page is recomposed from the cached donut');
        // Both donut-layer outcomes in one session: the cold GET missed the template, the
        // second one hit it after the page state was invalidated. Only the layer tells a
        // donut outcome apart from the resource one in the log.
        $miss = self::eventContextJsonOf($tree, 'cache_miss');
        $this->assertNotNull($miss);
        $this->assertStringContainsString('"layer":"donut"', $miss);
        $hit = self::eventContextJsonOf($tree, 'cache_hit');
        $this->assertNotNull($hit);
        $this->assertStringContainsString('"layer":"donut"', $hit);
    }

    public function testRuntimePrivateResponseSkipsDonutStoreAndOrdinaryResponsesStillStore(): void
    {
        $injector = $this->getInjector();
        $resource = $injector->getInstance(ResourceInterface::class);
        $logger = $injector->getInstance(SemanticLoggerInterface::class, CacheLog::class);

        // Ordinary (no runtime Cache-Control) responses store and hit normally.
        $ordinary = $resource->get('page://self/html/unstorable-donut', ['unstorable' => false]);
        $this->assertArrayHasKey(Header::CDN_CACHE_CONTROL, $ordinary->headers);
        $logger->flush();
        $resource->get('page://self/html/unstorable-donut', ['unstorable' => false]);
        $treeOrdinary = $this->flushAndValidate($logger);
        $this->assertContains('cache_hit', self::collectTypes($treeOrdinary));

        // The resource sets its own Cache-Control to private at runtime (e.g. a CSRF
        // token issuer): the donut write is skipped, the live response is still served
        // with its own header kept, and no CDN header is emitted.
        $ro = $resource->get('page://self/html/unstorable-donut');
        $this->assertSame('private', $ro->headers[Header::CACHE_CONTROL]);
        $this->assertArrayNotHasKey(Header::CDN_CACHE_CONTROL, $ro->headers);

        $tree = $this->flushAndValidate($logger);
        $putSkipped = self::eventContextJsonOf($tree, 'put_skipped');
        $this->assertNotNull($putSkipped);
        $this->assertStringContainsString('"reason":"unstorable"', $putSkipped);

        // Nothing was stored: a second GET of the same request misses again.
        $logger->flush();
        $resource->get('page://self/html/unstorable-donut');
        $tree2 = $this->flushAndValidate($logger);
        $this->assertNotNull(self::eventContextJsonOf($tree2, 'cache_miss'));
        $this->assertNull(self::eventContextJsonOf($tree2, 'cache_hit'));
    }

    public function testDonutCacheTemplateSkipsSaveWhenThePageWritesPrivateIntoItsOwnBody(): void
    {
        // A #[DonutCache] template holds only placeholders for an embedded hole's content -
        // but a page can also write a per-user value straight into its own body/view,
        // outside any hole, and that lands in the stored template verbatim.
        $injector = $this->getInjector();
        $resource = $injector->getInstance(ResourceInterface::class);
        $logger = $injector->getInstance(SemanticLoggerInterface::class, CacheLog::class);

        // Ordinary first: a normal #[DonutCache] page still saves its template, so the
        // next GET recomposes from it (refresh_donut), not a fresh donut miss.
        $resource->get('page://self/html/unstorable-donut-cache-template', ['unstorable' => false]);
        $logger->flush();
        $resource->get('page://self/html/unstorable-donut-cache-template', ['unstorable' => false]);
        $treeOrdinary = $this->flushAndValidate($logger);
        $this->assertNotNull(self::eventContextJsonOf($treeOrdinary, 'refresh_donut'), 'an ordinary #[DonutCache] page still saves and reuses its template');

        // The page sets its own Cache-Control to private: the template write must be
        // refused - otherwise the secret value, baked verbatim into the stored template,
        // is served to every later visitor.
        $ro = $resource->get('page://self/html/unstorable-donut-cache-template');
        $this->assertSame('private', $ro->headers[Header::CACHE_CONTROL]);

        $tree = $this->flushAndValidate($logger);
        $putSkipped = self::eventContextJsonOf($tree, 'put_skipped');
        $this->assertNotNull($putSkipped);
        $this->assertStringContainsString('"reason":"unstorable"', $putSkipped);

        // Nothing was stored: a second GET of the same request is a fresh donut miss
        // again, not a refresh_donut recomposed from a leaked template.
        $logger->flush();
        $resource->get('page://self/html/unstorable-donut-cache-template');
        $tree2 = $this->flushAndValidate($logger);
        $this->assertNull(self::eventContextJsonOf($tree2, 'refresh_donut'));
        $this->assertNotNull(self::eventContextJsonOf($tree2, 'cache_miss'));
    }

    public function testRepeatedUnstorableDonutGetDoesNotPurge(): void
    {
        foreach (['page://self/html/unstorable-donut', 'page://self/html/unstorable-donut-cache-template'] as $uri) {
            $purger = new FakeCountingPurger();
            $resource = $this->getInjector($purger)->getInstance(ResourceInterface::class);

            for ($i = 0; $i < 3; $i++) {
                $resource->get($uri);
            }

            $this->assertSame([], $purger->tags, $uri);
        }
    }

    public function testAClosureInADonutPageBodyIsNotStoredSoItNeitherFailsNorPurges(): void
    {
        $purger = new FakeCountingPurger();
        $resource = $this->getInjector($purger)->getInstance(ResourceInterface::class);
        ClosureBodyDonut::$calls = 0;

        for ($i = 0; $i < 3; $i++) {
            $resource->get('page://self/html/closure-body-donut');
        }

        $this->assertSame(1, ClosureBodyDonut::$calls, 'the page stores its rendered view, so later requests are served from it');
        $this->assertSame([], $purger->tags, 'no write replaces an entry');
    }

    public function testUnstorableDonutWriteStillDropsAnEarlierEntry(): void
    {
        $purger = new FakeCountingPurger();
        $injector = $this->getInjector($purger);
        $resource = $injector->getInstance(ResourceInterface::class);
        $storage = $injector->getInstance(ResourceStorageInterface::class);
        $donutRepository = $injector->getInstance(DonutRepositoryInterface::class);
        $uri = new Uri('page://self/html/unstorable-donut?unstorable=0');

        $ro = $resource->get((string) $uri);
        $this->assertNotNull($storage->get($uri));
        $this->assertNotNull($storage->getDonut($uri));
        $purger->reset();

        $ro->headers[Header::CACHE_CONTROL] = 'private';
        $donutRepository->putStatic($ro);
        $this->assertNull($storage->get($uri));
        $this->assertNull($storage->getDonut($uri));
        $this->assertNotSame([], $purger->tags);
    }

    public function testDonutCacheWithAMultiParamEmbedRendersAndRefreshesBothQueryParams(): void
    {
        // End-to-end through the real #[Embed] pipeline (URI-template expansion, not a
        // manually built request), through the project's standard `{{ hole }}` (no
        // `|raw`): the donut placeholder/view mapping and a later
        // ResourceDonut::refresh() must carry and re-resolve BOTH query parameters, not
        // just a single one, and the placeholder itself must survive Twig's default
        // HTML-escaping of its `&` (issue #232).
        $injector = $this->getInjector();
        $resource = $injector->getInstance(ResourceInterface::class);
        $storage = $injector->getInstance(ResourceStorageInterface::class);
        $logger = $injector->getInstance(SemanticLoggerInterface::class, CacheLog::class);

        $first = $resource->get('page://self/html/donut-cache-with-multi-param-query-hole');
        $this->assertStringNotContainsString('[le:', (string) $first->view, 'the escaped placeholder must be substituted, not leaked raw to the client');
        $this->assertStringContainsString('1-2', (string) $first->view, 'both query params resolved on the first (render) GET');

        // Drop just the hole's own state, leaving the page's donut template behind, so the
        // next GET takes the refresh path: ResourceDonut::refresh() re-parses the stored
        // [le:URI] placeholder and re-fetches it independently of the first render.
        $storage->invalidateTags([(new UriTag(new CacheIdentityFactory(new GlobalServerContext())))(new Uri('app://self/multi-param-query-hole?id=1&tag=2'))]);
        $logger->flush();

        $refreshed = $resource->get('page://self/html/donut-cache-with-multi-param-query-hole');
        $tree = $this->flushAndValidate($logger);
        $this->assertNotNull(self::eventContextJsonOf($tree, 'refresh_donut'), 'the page is recomposed from the cached donut');
        $this->assertStringContainsString('1-2', (string) $refreshed->view, 'refresh() re-fetched the hole by its full, multi-param URI, not a partial or query-less one');
    }

    /**
     * When cache A contains cache B, deleting B will automatically delete A as well.
     */
    public function testCacheDependency(): void
    {
        $injector = $this->getInjector();
        $resource = $injector->getInstance(ResourceInterface::class);
        $queryRepository = $injector->getInstance(QueryRepository::class);

        // Cache created.
        $resource->get('page://self/html/blog-posting');
        $blogState1 = $queryRepository->get(new Uri('page://self/html/blog-posting'));
        $this->assertInstanceOf(ResourceState::class, $blogState1);
        // When cache dependency is deleted, cache dependent automatically deleted
        $commentResult = $queryRepository->purge(new Uri('page://self/html/comment'));
        assert($commentResult);
        $blogState2 = $queryRepository->get(new Uri('page://self/html/blog-posting'));
        $this->assertNull($blogState2);
        // Cache created again.
        $resource->get('page://self/html/blog-posting');
        $blogState3 = $queryRepository->get(new Uri('page://self/html/blog-posting'));
        $this->assertInstanceOf(ResourceState::class, $blogState3);
    }

    public function testRefresh(): void
    {
        $injector = $this->getInjector();
        $resource = $injector->getInstance(ResourceInterface::class);
        $queryRepository = $injector->getInstance(QueryRepositoryInterface::class);
        $logger = $injector->getInstance(SemanticLoggerInterface::class, CacheLog::class);

        $resource->get('page://self/html/blog-posting');
        $purgeResult = $queryRepository->purge(new Uri('page://self/html/comment'));
        $this->assertTrue($purgeResult);
        $donutRo = $resource->get('page://self/html/blog-posting');
        $tree = $this->flushAndValidate($logger);
        $this->assertNotNull(self::eventContextJsonOf($tree, 'refresh_donut'), 'the page is recomposed from the cached donut');
        $this->assertStringContainsString('blog-posting-page', $donutRo->headers[Header::SURROGATE_KEY]);
    }

    public function testInvalidateTags(): void
    {
        $injector = $this->getInjector();
        $resource = $injector->getInstance(ResourceInterface::class);
        /** @var QueryRepositoryInterface $queryRepository */
        $queryRepository = $injector->getInstance(QueryRepositoryInterface::class);
        /** @var DonutRepositoryInterface $donutRepository */
        $donutRepository = $injector->getInstance(DonutRepositoryInterface::class);
        $resource->get('page://self/html/blog-posting');
        $ro1 = $queryRepository->get(new Uri('page://self/html/blog-posting'));
        $this->assertInstanceOf(ResourceState::class, $ro1);
        $donutRepository->invalidateTags([(new UriTag(new CacheIdentityFactory(new GlobalServerContext())))(new Uri('page://self/html/blog-posting'))]);
        $ro2 = $queryRepository->get(new Uri('page://self/html/blog-posting'));
        $this->assertNull($ro2);
    }

    public function testPurgeDropsTheStoredPage(): void
    {
        $injector = $this->getInjector();
        $resource = $injector->getInstance(ResourceInterface::class);
        $queryRepository = $injector->getInstance(QueryRepositoryInterface::class);
        $uri = new Uri('page://self/html/blog-posting');
        $resource->get((string) $uri);
        $this->assertInstanceOf(ResourceState::class, $queryRepository->get($uri));

        $queryRepository->purge($uri);

        $this->assertNull($queryRepository->get($uri));
    }

    public function testTopLevelPutStaticIsRootedInManualStoreScope(): void
    {
        $injector = $this->getInjector();
        $resource = $injector->getInstance(ResourceInterface::class);
        $donutRepository = $injector->getInstance(DonutRepositoryInterface::class);
        $logger = $injector->getInstance(SemanticLoggerInterface::class, CacheLog::class);

        $page = $resource->get('page://self/html/blog-posting');
        $logger->flush(); // drain the GET session: this is about the direct write that follows
        $donutRepository->putStatic($page, null, null);
        $tree = $this->flushAndValidate($logger);

        $this->assertNotNull(self::contextJsonOf($tree, 'manual_store'), 'a direct donut write is rooted as application-initiated');
        $close = self::closeContextJsonOf($tree, 'manual_store_result');
        $this->assertNotNull($close);
        $this->assertStringContainsString('"result":"stored"', $close);
        // Every event the write emits — the cleanup invalidation included, which therefore
        // no longer roots a manual_invalidate of its own — belongs to that one scope.
        $this->assertSame([], self::rootPointTypes($tree), 'nothing is left bare at the session root');
        $this->assertSame(
            [['depends_on', 'put_donut', 'cdn_headers', 'pre_write_cleanup', 'invalidate', 'save_donut_view', 'save_donut']],
            self::scopeEventTypeSequences($tree),
        );
    }

    public function testTopLevelPutDonutRecordsTheTemplateOnlyWrite(): void
    {
        $injector = $this->getInjector();
        $resource = $injector->getInstance(ResourceInterface::class);
        $donutRepository = $injector->getInstance(DonutRepositoryInterface::class);
        $logger = $injector->getInstance(SemanticLoggerInterface::class, CacheLog::class);

        $page = $resource->get('page://self/html/blog-posting');
        $logger->flush(); // drain the GET session: this is about the direct write that follows
        $donutRepository->putDonut($page, 30);
        $tree = $this->flushAndValidate($logger);

        // The un-cacheable sibling of the write above: the page is never stored as a
        // rendered view, so the shape is the same minus the two page-level saves.
        $this->assertSame([], self::rootPointTypes($tree), 'nothing is left bare at the session root');
        $this->assertSame(
            [['depends_on', 'put_donut', 'cdn_headers', 'pre_write_cleanup', 'invalidate', 'save_donut']],
            self::scopeEventTypeSequences($tree),
        );
    }

    public function testPageWithASharedCacheLifetimeHasTheBrowserRevalidateOnWriteRefreshAndHit(): void
    {
        $injector = $this->getInjector();
        $resource = $injector->getInstance(ResourceInterface::class);
        $logger = $injector->getInstance(SemanticLoggerInterface::class, CacheLog::class);
        $uri = 'page://self/html/blog-posting-s-max-age';

        $miss = $resource->get($uri);
        $hit = $resource->get($uri);
        $this->assertSame('max-age=0', $miss->headers[Header::CACHE_CONTROL]);
        $this->assertSame('max-age=0', $hit->headers[Header::CACHE_CONTROL]);

        $this->assertTrue($injector->getInstance(QueryRepositoryInterface::class)->purge(new Uri('page://self/html/comment')));
        $logger->flush();
        $refreshed = $resource->get($uri);
        $this->assertContains('refresh_donut', self::collectTypes($this->flushAndValidate($logger)));
        $this->assertSame('max-age=0', $refreshed->headers[Header::CACHE_CONTROL]);
        $this->assertSame('max-age=10, stale-while-revalidate=10', $refreshed->headers[Header::CDN_CACHE_CONTROL]);
        $this->assertSame('max-age=0', $resource->get($uri)->headers[Header::CACHE_CONTROL], 'the refreshed state is served as it was stored');
    }

    /** @return array<string, array{string, string, string}> */
    public static function declaredCacheControlProvider(): array
    {
        return [
            'max-age' => ['page://self/html/blog-posting-declared-max-age', 'max-age=60', 'max-age=60'],
        ];
    }

    #[DataProvider('declaredCacheControlProvider')]
    public function testPageStoredInsideItsOwnGetKeepsTheDeclaredCacheControlOnHitAndRefresh(string $uri, string $miss, string $stored): void
    {
        $injector = $this->getInjector();
        $resource = $injector->getInstance(ResourceInterface::class);
        $logger = $injector->getInstance(SemanticLoggerInterface::class, CacheLog::class);

        $this->assertSame($miss, $resource->get($uri)->headers[Header::CACHE_CONTROL]);
        $this->assertSame($stored, $resource->get($uri)->headers[Header::CACHE_CONTROL]);

        $this->assertTrue($injector->getInstance(QueryRepositoryInterface::class)->purge(new Uri('page://self/html/comment')));
        $logger->flush();
        $refreshed = $resource->get($uri);
        $this->assertContains('refresh_donut', self::collectTypes($this->flushAndValidate($logger)));
        $this->assertSame($stored, $refreshed->headers[Header::CACHE_CONTROL]);
        $this->assertSame($stored, $resource->get($uri)->headers[Header::CACHE_CONTROL]);
    }

    public function testPutStaticInsideResourceGetOpensNoManualScope(): void
    {
        $injector = $this->getInjector();
        $resource = $injector->getInstance(ResourceInterface::class);
        $logger = $injector->getInstance(SemanticLoggerInterface::class, CacheLog::class);

        // BlogPostingCacheControl::onGet() calls putStatic() itself: nested in the GET scope
        // the interceptor opened, the write stays an ordinary sequence of events there.
        $resource->get('page://self/html/blog-posting-cache-control');
        $tree = $this->flushAndValidate($logger);

        $types = self::collectTypes($tree);
        $this->assertContains('put_donut', $types);
        $this->assertNotContains('manual_store', $types, 'a nested donut write is framework-driven');
        $this->assertNotContains('manual_store_result', $types);
        $this->assertNotContains('manual_invalidate', $types);
    }

    public function testRefreshRecordsTheSkippedStateWriteWhenTheTemplateLifetimeHasLapsed(): void
    {
        $injector = $this->getInjector();
        $resource = $injector->getInstance(ResourceInterface::class);
        $storage = $injector->getInstance(ResourceStorageInterface::class);
        $logger = $injector->getInstance(SemanticLoggerInterface::class, CacheLog::class);

        // A template entry the pool still answers with, five seconds past the lifetime it
        // was stored with: re-saving the recomposed content would restart a lifetime the
        // template no longer has, so the write is recorded as skipped instead.
        $donut = new ResourceDonut(new DonutTemplate('cmt=' . ResourceDonut::placeholder('page://self/html/comment'), [], 200), 30, true, null, null, time() - 5, ['lapsed-tag']);
        $storage->saveDonut($this->uri, $donut, 30, ['lapsed-tag']);
        $logger->flush(); // drain the seed write: this test is about the refresh that follows, not the setup
        $page = $resource->get((string) $this->uri);
        $tree = $this->flushAndValidate($logger);

        $this->assertSame(200, $page->code);
        $this->assertNotNull(self::eventContextJsonOf($tree, 'refresh_donut'));
        $saveDonut = self::eventContextJsonOf($tree, 'save_donut');
        $this->assertNotNull($saveDonut);
        $this->assertStringContainsString('"requestedTtl":0', $saveDonut);
        $this->assertStringContainsString('"saved":false', $saveDonut);
    }

    public function testNegativeLifetimeIsRecordedAsTheZeroItIsStoredWith(): void
    {
        $injector = $this->getInjector();
        $resource = $injector->getInstance(ResourceInterface::class);
        $donutRepository = $injector->getInstance(DonutRepositoryInterface::class);
        $logger = $injector->getInstance(SemanticLoggerInterface::class, CacheLog::class);

        // A lifetime at or below zero is not a lifetime the storage can set, so the entry is
        // stored with no expiry and the request is recorded as the 0 that means exactly that.
        // Recording -1 would contradict the save events below it and violate the published
        // schema, which flushAndValidate checks.
        $page = $resource->get((string) $this->uri);
        $logger->flush();
        $donutRepository->putStatic($page, -1, -1);
        $tree = $this->flushAndValidate($logger);

        $putDonut = self::eventContextJsonOf($tree, 'put_donut');
        $this->assertNotNull($putDonut);
        $this->assertStringContainsString('"requestedTtl":0', $putDonut);
        $this->assertStringContainsString('"sMaxAge":0', $putDonut);
    }

    public function testDonutWriteBustsTheEntriesThatEmbedIt(): void
    {
        $injector = $this->getInjector();
        $resource = $injector->getInstance(ResourceInterface::class);
        $queryRepository = $injector->getInstance(QueryRepositoryInterface::class);
        $donutRepository = $injector->getInstance(DonutRepositoryInterface::class);

        // The blog posting embeds the comment, so its cached state carries the comment's URI
        // tag. Rewriting the comment cleans up that tag before saving, which is what keeps
        // the parent from serving a page built around the previous comment.
        $resource->get('page://self/html/blog-posting');
        $this->assertInstanceOf(ResourceState::class, $queryRepository->get($this->uri));

        $comment = $resource->get('page://self/html/comment');
        $donutRepository->putStatic($comment, null, null);

        $this->assertNull($queryRepository->get($this->uri));
    }

    public function testUncacheableDonutWriteDropsTheCachedState(): void
    {
        $injector = $this->getInjector();
        $resource = $injector->getInstance(ResourceInterface::class);
        $queryRepository = $injector->getInstance(QueryRepositoryInterface::class);
        $donutRepository = $injector->getInstance(DonutRepositoryInterface::class);

        // putDonut() stores the template only: the page is never served from a state again,
        // so the state a previous cacheable write left behind is cleaned up before the
        // template is saved. Skipping that cleanup would keep serving the stale page.
        $page = $resource->get((string) $this->uri);
        $this->assertInstanceOf(ResourceState::class, $queryRepository->get($this->uri));

        $donutRepository->putDonut($page, null);

        $this->assertNull($queryRepository->get($this->uri));
    }

    public function testManualDonutWriteClosesAsFailedWhenTheStoreThrows(): void
    {
        // The page comes from healthy pools, so only the write below meets the outage.
        $page = $this->getInjector()->getInstance(ResourceInterface::class)->get((string) $this->uri);

        $namespace = 'FakeVendor\HelloWorld';
        $module = ModuleFactory::getInstance($namespace);
        $module->override(new TwigModule([dirname(__DIR__) . '/tests/Fake/fake-app/var/templates']));
        $module->override(new class extends AbstractModule {
            protected function configure(): void
            {
                $pool = new FakeRefusingPool(new TagAwareAdapter(new ArrayAdapter()), refuseSave: false, throwOnSave: true);
                $this->bind(TagAwareAdapterInterface::class)->annotatedWith(ResourceObjectPool::class)->toInstance($pool);
            }
        });
        $injector = new Injector($module, __DIR__ . '/tmp');
        $donutRepository = $injector->getInstance(DonutRepositoryInterface::class);
        $logger = $injector->getInstance(SemanticLoggerInterface::class, CacheLog::class);

        // A direct donut write has no interceptor to degrade it, so the outage surfaces here.
        // Its scope must close as failed: closing `stored` while the caller catches an
        // exception is the log claiming a write that did not happen.
        try {
            $donutRepository->putStatic($page, null, null);
            $this->fail('expected the pool outage to surface from a direct donut write');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('cache server down', (string) $e->getPrevious()?->getMessage());
        }

        $tree = $this->flushAndValidate($logger);
        $close = self::closeContextJsonOf($tree, 'manual_store_result');
        $this->assertNotNull($close, 'the scope closes even though the write threw');
        $this->assertStringContainsString('"result":"failed"', $close);
    }

    /**
     * A 301 is stored and replayed as a 301
     *
     * The donut save gate skips 4xx and above only, so a 301 is stored, and the state
     * carries the code. Until it was restored the page answered 200 - with the Location
     * header still attached - from the second request on.
     */
    public function testRedirectStatusSurvivesTheCacheHit(): void
    {
        $resource = $this->getInjector()->getInstance(ResourceInterface::class);

        $miss = $resource->get('page://self/html/redirect-page');
        $this->assertSame(301, $miss->code, 'first request, cache miss');
        $hit = $resource->get('page://self/html/redirect-page');
        $this->assertSame(301, $hit->code, 'second request, cache hit');
        $this->assertSame('/html/blog-posting?id=0', $hit->headers['Location']);
    }

    /**
     * A stored 301 carries no validator and no CDN lifetime, but stays purgeable
     *
     * A validator on a 301 would let ConditionalResponse::isModified() answer 304 in its
     * place, and the Fastly and Akamai lifetime defaults are a year. Surrogate-Key is the
     * one header a stored 3xx does need: without it no invalidateTags() call reaches the
     * entry, and the redirect outlives the reason for it.
     */
    public function testStoredRedirectCarriesNoValidatorAndNoCdnLifetime(): void
    {
        $resource = $this->getInjector()->getInstance(ResourceInterface::class);

        $responses = ['cache miss' => $resource->get('page://self/html/redirect-page'), 'cache hit' => $resource->get('page://self/html/redirect-page')];
        foreach ($responses as $when => $ro) {
            $this->assertArrayNotHasKey(Header::ETAG, $ro->headers, $when);
            $this->assertArrayNotHasKey(Header::LAST_MODIFIED, $ro->headers, $when);
            $this->assertArrayNotHasKey(Header::CDN_CACHE_CONTROL, $ro->headers, $when);
            $this->assertArrayHasKey(Header::SURROGATE_KEY, $ro->headers, $when);
        }
    }

    /**
     * A 202 recomposed from its donut template is still a 202
     *
     * Purging the embedded child drops the stored page view but not the template, so this
     * request is answered by refreshDonut() - the path where the donut, not the page
     * state, is what has to carry the code, and the one that would hand a shared cache a
     * lifetime for a response that is not a 200.
     *
     * The page answers 202 rather than 301 on purpose: TwigRenderer replaces a redirect's
     * own template with its redirect page (TwigRenderer::isRedirect()), so a 301 composes
     * no children, its view is tagged exactly like its template, and no purge can reach
     * one without the other. A 2xx renders normally and can.
     */
    public function testAcceptedStatusSurvivesTheDonutRefresh(): void
    {
        $injector = $this->getInjector();
        $resource = $injector->getInstance(ResourceInterface::class);
        $queryRepository = $injector->getInstance(QueryRepositoryInterface::class);
        $logger = $injector->getInstance(SemanticLoggerInterface::class, CacheLog::class);

        $resource->get('page://self/html/accepted-page');
        $this->assertTrue($queryRepository->purge(new Uri('page://self/html/comment')));
        $refreshed = $resource->get('page://self/html/accepted-page');

        $tree = $this->flushAndValidate($logger);
        $this->assertNotNull(self::eventContextJsonOf($tree, 'refresh_donut'), 'the page is recomposed from the cached donut');
        $this->assertSame(202, $refreshed->code);
        $this->assertArrayNotHasKey(Header::ETAG, $refreshed->headers);
        $this->assertArrayNotHasKey(Header::CDN_CACHE_CONTROL, $refreshed->headers);
    }

    /**
     * A 204 with no body is stored and replayed as a 204
     *
     * A resource that has nothing to return leaves the body null, which ResourceDonut
     * rejected before the status code ever came into it.
     */
    public function testNoContentStatusSurvivesTheCacheHit(): void
    {
        $resource = $this->getInjector()->getInstance(ResourceInterface::class);

        $this->assertSame(204, $resource->get('page://self/html/no-content-page')->code, 'first request, cache miss');
        $this->assertSame(204, $resource->get('page://self/html/no-content-page')->code, 'second request, cache hit');
    }

    /**
     * The same 301 under #[DonutCache] is still a 301 on the next request
     *
     * This path stores the template only, so every later request is a refresh. It never
     * threw: it answered 200 with the Location header attached, which is the quieter half
     * of the same missing restore.
     */
    public function testDonutCacheRedirectStatusSurvivesTheRefresh(): void
    {
        $injector = $this->getInjector();
        $resource = $injector->getInstance(ResourceInterface::class);
        $logger = $injector->getInstance(SemanticLoggerInterface::class, CacheLog::class);

        $this->assertSame(301, $resource->get('page://self/html/redirect-donut')->code, 'first request');
        $this->assertSame(301, $resource->get('page://self/html/redirect-donut')->code, 'second request');
        $tree = $this->flushAndValidate($logger);
        $this->assertNotNull(self::eventContextJsonOf($tree, 'refresh_donut'), 'the second request is answered by the template refresh');
    }

    public function testDonutWriteResolvesFreshRendererPerWrite(): void
    {
        FakeCountingDonutRenderer::reset();
        $module = ModuleFactory::getInstance('FakeVendor\HelloWorld');
        $module->override(new TwigModule([dirname(__DIR__) . '/tests/Fake/fake-app/var/templates']));
        $module->override(new class extends AbstractModule {
            protected function configure(): void
            {
                $this->bind(DonutRendererInterface::class)->to(FakeCountingDonutRenderer::class);
            }
        });
        $injector = new Injector($module, __DIR__ . '/tmp');
        $resource = $injector->getInstance(ResourceInterface::class);
        $storage = $injector->getInstance(ResourceStorageInterface::class);

        $first = $resource->get('page://self/html/blog-posting');
        $this->assertStringContainsString('comment01', (string) $first->view);

        $storage->invalidateTags([
            (new UriTag(new CacheIdentityFactory(new GlobalServerContext())))(new Uri('page://self/html/blog-posting')),
        ]);
        $second = $resource->get('page://self/html/blog-posting');
        $this->assertStringContainsString('comment01', (string) $second->view);

        $instances = FakeCountingDonutRenderer::instances();
        $this->assertCount(2, $instances);
        $this->assertNotSame($instances[0], $instances[1]);
    }

    public function testRetryAfterRenderFailureResolvesHolePlaceholder(): void
    {
        $injector = $this->getInjector();
        $donutRepository = $injector->getInstance(DonutRepositoryInterface::class);
        $attempts = 0;
        $invoker = new class ($attempts) implements InvokerInterface {
            public function __construct(private int &$attempts)
            {
            }

            #[Override]
            public function invoke(AbstractRequest $request): ResourceObject
            {
                $this->attempts++;
                if ($this->attempts === 1) {
                    throw new RuntimeException('hole failed once');
                }

                $ro = $request->resourceObject;
                $ro->body = ['status' => 'healthy'];
                $ro->view = 'healthy';

                return $ro;
            }
        };
        $holeRo = new class extends ResourceObject {
        };
        $holeRo->uri = new Uri('app://self/flaky-hole');

        $holeRequest = new Request($invoker, $holeRo);
        $page = new class extends ResourceObject {
        };
        $page->uri = new Uri('page://self/retry-donut');
        $page->body = ['hole' => $holeRequest];
        $page->setRenderer(new class implements RenderInterface {
            #[Override]
            public function render(ResourceObject $ro): string
            {
                assert(is_array($ro->body));
                /** @var Stringable $hole */
                $hole = $ro->body['hole'];
                $ro->view = 'page:' . (string) $hole;

                return $ro->view;
            }
        });

        $threw = false;
        try {
            $donutRepository->putDonut($page, null);
        } catch (RuntimeException) {
            $threw = true;
        }

        $this->assertTrue($threw, 'first write fails while rendering the hole');
        $this->assertSame($holeRequest, $page->body['hole'], 'failed render restores the original embedded request');

        $retried = $donutRepository->putDonut($page, null);
        $this->assertSame('page:healthy', $retried->view);
        $this->assertStringNotContainsString('[le2:', (string) $retried->view);
    }

    public function testRetryAfterRenderFailureRestoresArrayObjectBody(): void
    {
        $injector = $this->getInjector();
        $donutRepository = $injector->getInstance(DonutRepositoryInterface::class);
        $attempts = 0;
        $invoker = new class ($attempts) implements InvokerInterface {
            public function __construct(private int &$attempts)
            {
            }

            #[Override]
            public function invoke(AbstractRequest $request): ResourceObject
            {
                $this->attempts++;
                if ($this->attempts === 1) {
                    throw new RuntimeException('hole failed once');
                }

                $ro = $request->resourceObject;
                $ro->body = ['status' => 'healthy'];
                $ro->view = 'healthy';

                return $ro;
            }
        };
        $holeRo = new class extends ResourceObject {
        };
        $holeRo->uri = new Uri('app://self/flaky-hole');

        $holeRequest = new Request($invoker, $holeRo);
        $body = new ArrayObject(['hole' => $holeRequest]);
        $page = new class extends ResourceObject {
        };
        $page->uri = new Uri('page://self/retry-donut-array-object');
        $page->body = $body;
        $page->setRenderer(new class implements RenderInterface {
            #[Override]
            public function render(ResourceObject $ro): string
            {
                assert($ro->body instanceof ArrayObject);
                /** @var Stringable $hole */
                $hole = $ro->body['hole'];
                $ro->view = 'page:' . (string) $hole;

                return $ro->view;
            }
        });

        $threw = false;
        try {
            $donutRepository->putDonut($page, null);
        } catch (RuntimeException) {
            $threw = true;
        }

        $this->assertTrue($threw);
        $this->assertSame($holeRequest, $body['hole'], 'failed render restores the original request in an ArrayObject body');

        $retried = $donutRepository->putDonut($page, null);
        $this->assertSame('page:healthy', $retried->view);
    }

    public function testEveryBuiltInCdnHeaderIsInTheRecordedSet(): void
    {
        // cdn_headers records the headers named in HeaderSetter::CDN_FACING_HEADERS. Every string
        // constant a bound-able setter declares is a header the log must know.
        $known = HeaderSetter::CDN_FACING_HEADERS;

        $setters = [];
        // Two explicit globs, not GLOB_BRACE: a brace pattern that does not expand returns
        // fewer files without an error, which would silently skip the Cdn/ half.
        foreach (['' => '/src/*.php', 'Internal\\' => '/src/Internal/*.php', 'Cdn\\' => '/src/Cdn/*.php'] as $prefix => $pattern) {
            foreach ((array) glob(dirname(__DIR__) . $pattern) as $file) {
                $class = 'BEAR\QueryRepository\\' . $prefix . basename((string) $file, '.php');
                if (class_exists($class) && is_subclass_of($class, CdnCacheControlHeaderSetterInterface::class)) {
                    $setters[] = $class;
                }
            }
        }

        // Both halves must be proven scanned: the default setter lives in src/, the flavors
        // in src/Cdn/ - asserting only the former would let the Cdn/ half find nothing.
        $this->assertContains(CdnCacheControlHeaderSetter::class, $setters, 'discovery sees the default setter');
        $this->assertContains(FastlyCacheControlHeaderSetter::class, $setters, 'discovery sees the Cdn/ directory');
        $this->assertContains(AkamaiCacheControlHeaderSetter::class, $setters, 'discovery sees the Cdn/ directory');
        foreach ($setters as $setter) {
            foreach ((new ReflectionClass($setter))->getConstants() as $name => $value) {
                if (! is_string($value)) {
                    continue;
                }

                $this->assertContains($value, $known, "$setter::$name names a CDN-facing header the log does not record");
            }
        }
    }
}
