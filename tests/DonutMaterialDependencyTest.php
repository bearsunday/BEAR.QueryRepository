<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\QueryRepository\Internal\BaseUriTag;
use BEAR\QueryRepository\Internal\CacheDependency;
use BEAR\QueryRepository\Internal\CacheDependencyCollector;
use BEAR\QueryRepository\Internal\CacheIdentityFactory;
use BEAR\QueryRepository\Internal\CacheLogScope;
use BEAR\QueryRepository\Internal\CacheTags;
use BEAR\QueryRepository\Internal\DeclaredCacheControl;
use BEAR\QueryRepository\Internal\DependsOnProgressStore;
use BEAR\QueryRepository\Internal\DependsOnRows;
use BEAR\QueryRepository\Internal\DependsOnTags;
use BEAR\QueryRepository\Internal\DonutRepository;
use BEAR\QueryRepository\Internal\EmbeddedUris;
use BEAR\QueryRepository\Internal\GlobalServerContext;
use BEAR\QueryRepository\Internal\HeaderSetter;
use BEAR\QueryRepository\Internal\ReplacedEntry;
use BEAR\QueryRepository\Internal\RequiredParameterCheck;
use BEAR\QueryRepository\Internal\ResourceParamSources;
use BEAR\QueryRepository\Internal\UriTemplates;
use BEAR\RepositoryModule\Annotation\CacheLog;
use BEAR\Resource\AbstractUri;
use BEAR\Resource\ResourceInterface;
use BEAR\Resource\ResourceObject;
use BEAR\Resource\Uri;
use FakeVendor\HelloWorld\Resource\Page\Html\MutableComment;
use Koriym\SemanticLogger\SemanticLoggerInterface;
use Madapaja\TwigModule\TwigModule;
use Override;
use PHPUnit\Framework\TestCase;
use Ray\Di\Injector;
use Ray\Di\InjectorInterface;
use Ray\Di\ProviderInterface;

use function array_filter;
use function array_values;
use function dirname;
use function explode;
use function str_contains;
use function str_replace;

/**
 * A #[DonutCache] page's embedded child is tagged as a dependency ("material") when the
 * page's own onGet() already read it - as opposed to a pure hole, which the renderer runs
 * later and whose tag never reaches the template (DonutDependencyEvidenceTest covers the
 * unaffected pure-hole case).
 */
class DonutMaterialDependencyTest extends TestCase
{
    use SemanticLogTreeTrait;

    private const string PAGE_WITH_CACHEABLE_MATERIAL = 'page://self/html/donut-cache-with-material';
    private const string CACHEABLE_MATERIAL_CHILD = 'page://self/html/comment';
    private const string CACHEABLE_MATERIAL_CHILD_URI_TAG = '_html_comment_';
    private const string CACHEABLE_MATERIAL_CHILD_SURROGATE_KEY = 'comment01';

    private const string PAGE_WITH_DONUT_MATERIAL = 'page://self/html/donut-cache-with-donut-child-material';
    private const string DONUT_MATERIAL_CHILD = 'page://self/html/donut-material-child';
    private const string DONUT_MATERIAL_CHILD_URI_TAG = '_html_donut-material-child_';

    private const string PAGE_WITH_TAGGED_HEADER_HOLE = 'page://self/html/donut-cache-with-tagged-header-hole';
    private const string TAGGED_HEADER_CHILD = 'page://self/html/tagged-header-default-child';
    private const string TAGGED_HEADER_CHILD_URI_TAG = '_html_tagged-header-default-child_';
    private const string TAGGED_HEADER_CHILD_SURROGATE_KEY = 'tagged-header-default-child';

    private const string PAGE_WITH_MUTABLE_HOLE = 'page://self/html/donut-cache-with-mutable-hole';
    private const string MUTABLE_CHILD = 'page://self/html/mutable-comment';

    private const string PAGE_WITH_MUTABLE_MATERIAL = 'page://self/html/donut-cache-with-mutable-material';
    private const string PAGE_READING_UNTAGGED_CHILD = 'page://self/html/counter-donut';

    private const string PAGE_RESPONSE_WITH_MUTABLE_MATERIAL = 'page://self/html/cacheable-response-with-material';

    private const string PAGE_WITH_PLAIN_ETAG_MATERIAL = 'page://self/html/donut-cache-with-plain-etag-material';
    private const string PLAIN_ETAG_MATERIAL_CHILD = 'page://self/html/plain-cacheable-child';
    private const string PLAIN_ETAG_MATERIAL_CHILD_URI_TAG = '_html_plain-cacheable-child_';

    private ResourceInterface $resource;
    private QueryRepositoryInterface $queryRepository;
    private ResourceStorageInterface $storage;
    private SemanticLoggerInterface $logger;
    private InjectorInterface $injector;

    protected function setUp(): void
    {
        $this->injector = new Injector(ModuleFactory::getInstance('FakeVendor\HelloWorld'), __DIR__ . '/tmp');
        $module = ModuleFactory::getInstance('FakeVendor\HelloWorld');
        $module->override(new TwigModule([dirname(__DIR__) . '/tests/Fake/fake-app/var/templates']));
        $injector = new Injector($module, __DIR__ . '/tmp');
        $this->resource = $injector->getInstance(ResourceInterface::class);
        $this->queryRepository = $injector->getInstance(QueryRepositoryInterface::class);
        $this->storage = $injector->getInstance(ResourceStorageInterface::class);
        $this->logger = $injector->getInstance(SemanticLoggerInterface::class, CacheLog::class);

        MutableComment::$comment = 'comment-a';

        parent::setUp();
    }

    protected function tearDown(): void
    {
        MutableComment::$comment = 'comment-a';

        parent::tearDown();
    }

    public function testMaterialChildTagsReachTheStoredTemplateAndADependsOnEdgeIsLogged(): void
    {
        $this->resource->get(self::PAGE_WITH_CACHEABLE_MATERIAL);
        $tree = $this->flushAndValidate($this->logger);

        $saveDonut = self::eventContextsJsonOf($tree, 'save_donut', self::PAGE_WITH_CACHEABLE_MATERIAL);
        $this->assertCount(1, $saveDonut);
        $this->assertStringContainsString('"' . self::CACHEABLE_MATERIAL_CHILD_URI_TAG . '"', $saveDonut[0], "the child's URI tag reaches the stored template");
        $this->assertStringContainsString('"' . self::CACHEABLE_MATERIAL_CHILD_SURROGATE_KEY . '"', $saveDonut[0], "the child's own Surrogate-Key reaches the stored template");

        $edges = self::dependsOnEdgesFrom($tree, self::PAGE_WITH_CACHEABLE_MATERIAL);
        $this->assertCount(1, $edges, 'reading the embedded child in onGet() makes it a material, so depends() runs for it');
        $this->assertStringContainsString('"child":"' . self::CACHEABLE_MATERIAL_CHILD . '"', $edges[0]);
        $this->assertSame([], self::skippedChildrenOf($tree, self::PAGE_WITH_CACHEABLE_MATERIAL), 'a material is an edge, never also reported as skipped');
    }

    public function testAHoleSaysWhyThePageHasNoDependsOnEdge(): void
    {
        $this->resource->get(self::PAGE_WITH_MUTABLE_HOLE);
        $tree = $this->flushAndValidate($this->logger);

        $this->assertSame([], self::dependsOnEdgesFrom($tree, self::PAGE_WITH_MUTABLE_HOLE));
        $this->assertSame(
            ['{"parent":"' . self::PAGE_WITH_MUTABLE_HOLE . '","child":"' . self::MUTABLE_CHILD . '","reason":"no_body"}'],
            self::skippedChildrenOf($tree, self::PAGE_WITH_MUTABLE_HOLE),
        );
    }

    public function testAChildReadWithoutATagIsADependency(): void
    {
        $this->resource->get(self::PAGE_READING_UNTAGGED_CHILD);
        $tree = $this->flushAndValidate($this->logger);

        $edges = self::dependsOnEdgesFrom($tree, self::PAGE_READING_UNTAGGED_CHILD);
        $this->assertCount(1, $edges, 'the page read the child, so it ran with a body - its key is the page\'s, tagged or not');
        $this->assertStringContainsString('"child":"app://self/counter"', $edges[0]);
        $this->assertSame([], self::skippedChildrenOf($tree, self::PAGE_READING_UNTAGGED_CHILD));
    }

    public function testPurgingTheMaterialChildMakesTheNextGetAFreshMiss(): void
    {
        $this->resource->get(self::PAGE_WITH_CACHEABLE_MATERIAL);
        $this->flushAndValidate($this->logger);

        $purged = $this->queryRepository->purge(new Uri(self::CACHEABLE_MATERIAL_CHILD));
        $this->assertTrue($purged);
        $this->flushAndValidate($this->logger);

        $this->resource->get(self::PAGE_WITH_CACHEABLE_MATERIAL);
        $tree = $this->flushAndValidate($this->logger);

        $close = self::scopeCloseOf($tree, 'get', self::PAGE_WITH_CACHEABLE_MATERIAL);
        $this->assertNotNull($close);
        $this->assertSame('cache_miss', $close[0], "the child's own tag was on the template, so the purge took the template with it");
        $this->assertStringContainsString('"layer":"donut-view"', $close[1]);
        $this->assertNotSame([], self::eventContextsJsonOf($tree, 'put_donut', self::PAGE_WITH_CACHEABLE_MATERIAL), 'a fresh miss re-runs onGet() and re-composes the template, not just a hole-only refresh');
        $this->assertNotSame([], self::dependsOnEdgesFrom($tree, self::PAGE_WITH_CACHEABLE_MATERIAL), 'the re-composition reads the child again, so it is re-classified as a material too');
    }

    /**
     * The log-shape proof above (cache_miss + put_donut + depends_on) does not by itself
     * show the served content actually changed - a constant-valued child could pass it
     * vacuously. This drives a mutable material end to end: the page's own view must
     * carry the child's new value after the purge, not the one baked into the old
     * template.
     */
    public function testPurgingTheMaterialChildServesFreshContentOnTheNextGet(): void
    {
        MutableComment::$comment = 'comment-a';
        $first = $this->resource->get(self::PAGE_WITH_MUTABLE_MATERIAL);
        $this->assertStringContainsString('comment-a', (string) $first->view);
        $this->flushAndValidate($this->logger);

        MutableComment::$comment = 'comment-b';
        $purged = $this->queryRepository->purge(new Uri(self::MUTABLE_CHILD));
        $this->assertTrue($purged);
        $this->flushAndValidate($this->logger);

        $second = $this->resource->get(self::PAGE_WITH_MUTABLE_MATERIAL);
        $tree = $this->flushAndValidate($this->logger);

        $this->assertStringContainsString('comment-b', (string) $second->view, 'the purge reached the material-tagged template, so the recomposed page carries the new value');
        $this->assertStringNotContainsString('comment-a', (string) $second->view);

        $close = self::scopeCloseOf($tree, 'get', self::PAGE_WITH_MUTABLE_MATERIAL);
        $this->assertNotNull($close);
        $this->assertSame('cache_miss', $close[0]);
        $this->assertNotSame([], self::dependsOnEdgesFrom($tree, self::PAGE_WITH_MUTABLE_MATERIAL));
    }

    /**
     * `#[CacheableResponse]` material classification mirrors `#[DonutCache]`: the child
     * is both read in onGet() (a material) and rendered as the template's own hole.
     */
    public function testCacheableResponseMaterialTagsBothTheTemplateAndTheResponse(): void
    {
        $this->resource->get(self::PAGE_RESPONSE_WITH_MUTABLE_MATERIAL);
        $tree = $this->flushAndValidate($this->logger);

        $childUriTag = (new UriTag(new CacheIdentityFactory(new GlobalServerContext())))(new Uri(self::MUTABLE_CHILD));
        $saveDonut = self::eventContextsJsonOf($tree, 'save_donut', self::PAGE_RESPONSE_WITH_MUTABLE_MATERIAL);
        $this->assertCount(1, $saveDonut);
        $this->assertStringContainsString('"' . $childUriTag . '"', $saveDonut[0], "the child's URI tag reaches the stored template");

        $saveView = self::eventContextsJsonOf($tree, 'save_donut_view', self::PAGE_RESPONSE_WITH_MUTABLE_MATERIAL);
        $this->assertCount(1, $saveView);
        $this->assertStringContainsString('"' . $childUriTag . '"', $saveView[0], "the child's URI tag reaches the response's own entry too");

        $this->assertNotSame([], self::dependsOnEdgesFrom($tree, self::PAGE_RESPONSE_WITH_MUTABLE_MATERIAL));
    }

    public function testCacheableResponsePurgingTheMaterialChildServesFreshContentOnTheNextGet(): void
    {
        MutableComment::$comment = 'comment-a';
        $first = $this->resource->get(self::PAGE_RESPONSE_WITH_MUTABLE_MATERIAL);
        $this->assertStringContainsString('comment-a', (string) $first->view);
        $this->flushAndValidate($this->logger);

        MutableComment::$comment = 'comment-b';
        $purged = $this->queryRepository->purge(new Uri(self::MUTABLE_CHILD));
        $this->assertTrue($purged);
        $this->flushAndValidate($this->logger);

        $second = $this->resource->get(self::PAGE_RESPONSE_WITH_MUTABLE_MATERIAL);
        $tree = $this->flushAndValidate($this->logger);

        $this->assertStringContainsString('comment-b', (string) $second->view, "the material tag reached the template, so purging the child drops it and the next GET rebuilds with the child's fresh value");
        $this->assertStringNotContainsString('comment-a', (string) $second->view);

        $close = self::scopeCloseOf($tree, 'get', self::PAGE_RESPONSE_WITH_MUTABLE_MATERIAL);
        $this->assertNotNull($close);
        $this->assertSame('cache_miss', $close[0]);
    }

    public function testADonutCacheChildIsClassifiedThroughItsOwnSurrogateKeyNotAnEtag(): void
    {
        $this->resource->get(self::PAGE_WITH_DONUT_MATERIAL);
        $tree = $this->flushAndValidate($this->logger);

        $edges = self::dependsOnEdgesFrom($tree, self::PAGE_WITH_DONUT_MATERIAL);
        $this->assertCount(1, $edges, 'the child was read in onGet(), so it is still classified as a material through its Surrogate-Key');
        $this->assertStringContainsString('"child":"' . self::DONUT_MATERIAL_CHILD . '"', $edges[0]);

        $saveDonut = self::eventContextsJsonOf($tree, 'save_donut', self::PAGE_WITH_DONUT_MATERIAL);
        $this->assertCount(1, $saveDonut);
        $this->assertStringContainsString('"' . self::DONUT_MATERIAL_CHILD_URI_TAG . '"', $saveDonut[0], "the child's URI tag reaches the stored template");

        $child = $this->resource->get(self::DONUT_MATERIAL_CHILD);
        $this->assertArrayNotHasKey(Header::ETAG, $child->headers, 'a #[DonutCache] child never gets an ETag - the only signal available is its Surrogate-Key');
    }

    /**
     * Every other material fixture's child also carries a Surrogate-Key, so a mutant that
     * classifies through Surrogate-Key alone (ignoring the ETag branch) would stay green
     * against them. This child declares no key of its own - only its own interceptor's
     * ETag ever reaches its headers - pinning the ETag side of classifyMaterials().
     */
    public function testAPlainCacheableChildWithNoSurrogateKeyIsClassifiedThroughItsEtag(): void
    {
        $this->resource->get(self::PAGE_WITH_PLAIN_ETAG_MATERIAL);
        $tree = $this->flushAndValidate($this->logger);

        $edges = self::dependsOnEdgesFrom($tree, self::PAGE_WITH_PLAIN_ETAG_MATERIAL);
        $this->assertCount(1, $edges, 'the child carries only an ETag, no Surrogate-Key - it must still be classified as a material');
        $this->assertStringContainsString('"child":"' . self::PLAIN_ETAG_MATERIAL_CHILD . '"', $edges[0]);

        $saveDonut = self::eventContextsJsonOf($tree, 'save_donut', self::PAGE_WITH_PLAIN_ETAG_MATERIAL);
        $this->assertCount(1, $saveDonut);
        $this->assertStringContainsString('"' . self::PLAIN_ETAG_MATERIAL_CHILD_URI_TAG . '"', $saveDonut[0], "the child's URI tag reaches the stored template");
    }

    /**
     * A child class that declares Surrogate-Key as a $headers property default already
     * carries that header before onGet() ever runs, so a parent that only embeds it as a
     * hole (never reading it) still misclassifies it as a material (documented known
     * limit). The regression this pins is narrower: with the unset removed from
     * CacheDependency::depends(), the child's own write must keep its own key - losing it
     * would strip the key from both the child's independent cache entry and its own
     * response.
     */
    public function testAChildTaggedThroughAHeaderDefaultKeepsItsOwnKeyAfterBeingMisreadAsAMaterial(): void
    {
        $this->resource->get(self::PAGE_WITH_TAGGED_HEADER_HOLE);
        $tree = $this->flushAndValidate($this->logger);

        $edges = self::dependsOnEdgesFrom($tree, self::PAGE_WITH_TAGGED_HEADER_HOLE);
        $this->assertCount(1, $edges, 'the property-default header makes this pure hole look like a material');

        $saveValue = self::eventContextsJsonOf($tree, 'save_value', self::TAGGED_HEADER_CHILD);
        $this->assertCount(1, $saveValue);
        $this->assertStringContainsString('"' . self::TAGGED_HEADER_CHILD_SURROGATE_KEY . '"', $saveValue[0], "the child's own key must survive depends() to reach its own entry");
        $this->assertStringContainsString('"' . self::TAGGED_HEADER_CHILD_URI_TAG . '"', $saveValue[0]);

        $direct = $this->resource->get(self::TAGGED_HEADER_CHILD);
        $this->assertSame(self::TAGGED_HEADER_CHILD_SURROGATE_KEY, $direct->headers[Header::SURROGATE_KEY] ?? null, "the child's own response keeps its own key too");
    }

    /**
     * A second full MISS of the same page in one long-running container must render the hole's
     * FRESH content, not the first MISS's stale view.
     */
    public function testASecondFullMissOfTheSamePageRendersTheFreshHoleContent(): void
    {
        $first = $this->resource->get(self::PAGE_WITH_MUTABLE_HOLE);
        $this->assertStringContainsString('comment-a', (string) $first->view);
        $this->flushAndValidate($this->logger);

        MutableComment::$comment = 'comment-b';
        // Purging only the page's own tag would leave the template hit and fall into
        // refreshDonut() (a different, unaffected code path) - the template AND the hole's
        // own entry both have to go, forcing doPutDonut() to run create()/render() again.
        $this->storage->invalidateTags([
            (new UriTag(new CacheIdentityFactory(new GlobalServerContext())))(new Uri(self::PAGE_WITH_MUTABLE_HOLE)),
            (new UriTag(new CacheIdentityFactory(new GlobalServerContext())))(new Uri(self::MUTABLE_CHILD)),
        ]);
        $this->flushAndValidate($this->logger);

        $second = $this->resource->get(self::PAGE_WITH_MUTABLE_HOLE);
        $this->flushAndValidate($this->logger);

        $this->assertStringContainsString('comment-b', (string) $second->view);
        $this->assertStringNotContainsString('comment-a', (string) $second->view, 'the second MISS must not replay the first MISS\'s stale hole view');
    }

    /**
     * A DI-bound repository always gets the container's own CacheDependencyInterface
     * binding, which never exercises the `?? new CacheDependency(...)` default - only a
     * manually constructed repository does. That default must still honour the UriTag
     * such a caller actually passed, not a bare `new UriTag(new CacheIdentityFactory(new GlobalServerContext()))`.
     */
    public function testAManuallyConstructedRepositoryUsesItsOwnUriTagForTheDefaultCacheDependency(): void
    {
        [$resource, $repository] = $this->manuallyConstructedRepository();

        // uri() (not newRequest(), unavailable before bear/resource 1.2x) is the same GET
        // request #[Embed] itself builds; run once so its headers carry the material
        // signal classifyMaterials() reads.
        $childRequest = $resource->uri(self::CACHEABLE_MATERIAL_CHILD);
        $childRequest();

        $parent = new class extends ResourceObject {
        };
        $parent->uri = new Uri('page://self/dep/unit-manual-parent');
        $parent->body = ['comment' => $childRequest];

        $result = $repository->putDonut($parent, null);

        $this->assertContains('customtag_page___self_html_comment', explode(' ', $result->headers[Header::SURROGATE_KEY] ?? ''), "the default CacheDependency must tag the child with THIS repository's own UriTag, not a bare new UriTag(new CacheIdentityFactory(new GlobalServerContext()))");
    }

    /** The hole's group tag reaches the view, so a purge of the hole's bare URI recomposes the page. */
    public function testBarePurgeReachesAPageRenderingAQueryVariantAsAHole(): void
    {
        $page = (string) $this->resource->get('page://self/html/variant-hole-parent');
        $this->assertSame($page, (string) $this->resource->get('page://self/html/variant-hole-parent'), 'precondition: warm cache');

        $this->queryRepository->purge(new Uri('app://self/optional-param?id=1'));

        $this->assertNotSame($page, (string) $this->resource->get('page://self/html/variant-hole-parent'));
    }

    /** A recomposed page keeps its hole's tags, as the first write does, so the hole can be purged again. */
    public function testPurgeOfAHoleReachesThePageAgainAfterItWasRecomposed(): void
    {
        $first = (string) $this->resource->get('page://self/html/variant-hole-parent');
        $this->queryRepository->purge(new Uri('app://self/optional-param?id=1&page=2'));
        $recomposed = (string) $this->resource->get('page://self/html/variant-hole-parent');
        $this->assertNotSame($first, $recomposed, 'precondition: the first purge recomposes the page');

        $this->queryRepository->purge(new Uri('app://self/optional-param?id=1&page=2'));

        $this->assertNotSame($recomposed, (string) $this->resource->get('page://self/html/variant-hole-parent'));
    }

    /** With a custom UriTag, a static donut page's CDN header carries the group tag in that format, the one purge() invalidates. */
    public function testAStaticDonutPageCarriesTheGroupTagInTheCustomUriTagFormat(): void
    {
        [, $repository] = $this->manuallyConstructedRepository();
        $page = new class extends ResourceObject {
            public function onGet(int $page = 1): static
            {
                return $this;
            }
        };
        $page->uri = new Uri('page://self/dep/unit-paged?page=2');
        $page->body = [];

        $result = $repository->putStatic($page);

        $this->assertContains('grp-customtag_page___self_dep_unit-paged', explode(' ', $result->headers[Header::SURROGATE_KEY] ?? ''));
    }

    /** With a custom UriTag, a donut page carries a child's #[DependsOn] tag in that format, the one a purge of the named URI invalidates */
    public function testADonutPageCarriesAChildsDependsOnTagInTheCustomUriTagFormat(): void
    {
        [$resource, $repository] = $this->manuallyConstructedRepository();
        $childRequest = $resource->uri('app://self/rows/plain?channelId=c1');
        $childRequest();
        $parent = new class extends ResourceObject {
        };
        $parent->uri = new Uri('page://self/dep/unit-depends-on-parent');
        $parent->body = ['list' => $childRequest];

        $result = $repository->putDonut($parent, null);

        $this->assertContains('customtag_app___self_rows_taxonomy_ulid=c1', explode(' ', $result->headers[Header::SURROGATE_KEY] ?? ''));
    }

    /** @return array{ResourceInterface, DonutRepository} */
    private function manuallyConstructedRepository(): array
    {
        $module = ModuleFactory::getInstance('FakeVendor\HelloWorld');
        $module->override(new TwigModule([dirname(__DIR__) . '/tests/Fake/fake-app/var/templates']));
        $injector = new Injector($module, __DIR__ . '/tmp');
        $resource = $injector->getInstance(ResourceInterface::class);
        $uriTag = new class implements UriTagInterface {
            #[Override]
            public function __invoke(AbstractUri $uri): string
            {
                return 'customtag_' . str_replace(['/', '?', '&', ':'], '_', (string) $uri);
            }

            #[Override]
            public function fromAssoc(string $uriTemplate, array $assoc): string
            {
                return '';
            }
        };
        $identityFactory = $this->injector->getInstance(CacheIdentityFactory::class);
        $baseUriTag = new BaseUriTag($uriTag, $identityFactory);
        $cacheTags = new CacheTags($uriTag, $baseUriTag, $identityFactory);
        $storage = $injector->getInstance(ResourceStorageInterface::class);
        $logger = $injector->getInstance(SemanticLoggerInterface::class, CacheLog::class);
        $sources = new ResourceParamSources($resource, $storage, $cacheTags);
        $dependsOnTags = new DependsOnTags(new DependsOnRows(), new UriTemplates(), $uriTag, $resource, $storage, $identityFactory, $sources, $baseUriTag, new EmbeddedUris(new UriTemplates(), $resource), new RequiredParameterCheck($resource, new UriTemplates()), new DependsOnProgressStore());

        return [
            $resource,
            new DonutRepository(
                $injector->getInstance(QueryRepositoryInterface::class),
                $injector->getInstance(HeaderSetter::class),
                $storage,
                $resource,
                new CacheLogScope($logger),
                /** @implements ProviderInterface<DonutRendererInterface> */
                new class ($injector) implements ProviderInterface {
                    public function __construct(private readonly InjectorInterface $injector)
                    {
                    }

                    #[Override]
                    public function get(): DonutRendererInterface
                    {
                        return $this->injector->getInstance(DonutRendererInterface::class);
                    }
                },
                new DeclaredCacheControl(),
                new ReplacedEntry($logger, $storage, $uriTag),
                $cacheTags,
                new CacheDependencyCollector($dependsOnTags, $sources, new CacheDependency($cacheTags, $logger), $cacheTags, $identityFactory, $logger),
            ),
        ];
    }

    /**
     * @param array<string, mixed> $tree
     *
     * @return list<string>
     */
    private static function dependsOnEdgesFrom(array $tree, string $parent): array
    {
        $edges = self::eventContextsJsonOf($tree, 'depends_on');

        return array_values(array_filter($edges, static fn (string $json): bool => str_contains($json, '"parent":"' . $parent . '"')));
    }
}
