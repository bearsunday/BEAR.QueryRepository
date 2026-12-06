<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\QueryRepository\Internal\BaseUriTag;
use BEAR\QueryRepository\Internal\CacheDependency;
use BEAR\QueryRepository\Internal\CacheIdentityFactory;
use BEAR\QueryRepository\Internal\CacheTags;
use BEAR\QueryRepository\Internal\GlobalServerContext;
use BEAR\RepositoryModule\Annotation\CacheLog;
use BEAR\Resource\Module\HalModule;
use BEAR\Resource\ResourceInterface;
use BEAR\Resource\ResourceObject;
use BEAR\Resource\Uri;
use Koriym\SemanticLogger\NullSemanticLogger;
use Koriym\SemanticLogger\SemanticLogger;
use Koriym\SemanticLogger\SemanticLoggerInterface;
use Override;
use PHPUnit\Framework\TestCase;
use Ray\Di\AbstractModule;
use Ray\Di\Injector;
use Ray\Di\InjectorInterface;

use function array_map;
use function array_merge;
use function array_unique;
use function array_values;
use function assert;
use function explode;
use function is_array;
use function json_decode;

class CacheDependencyTest extends TestCase
{
    use SemanticLogTreeTrait;

    private ResourceInterface $resource;
    private QueryRepositoryInterface $repository;
    private ResourceStorageInterface $storage;
    private FakeCountingPurger $purger;
    private SemanticLoggerInterface $logger;
    private InjectorInterface $injector;

    protected function setUp(): void
    {
        $this->injector = new Injector(ModuleFactory::getInstance('FakeVendor\HelloWorld'), __DIR__ . '/tmp');
        $namespace = 'FakeVendor\HelloWorld';
        $this->purger = new FakeCountingPurger();
        $purger = $this->purger;
        $module = ModuleFactory::getInstance($namespace);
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
        $injector = new Injector($module, __DIR__ . '/tmp');
        $this->repository = $injector->getInstance(QueryRepositoryInterface::class);
        $this->resource = $injector->getInstance(ResourceInterface::class);
        $this->storage = $injector->getInstance(ResourceStorageInterface::class);
        $this->logger = $injector->getInstance(SemanticLoggerInterface::class, CacheLog::class);

        parent::setUp();
    }

    /**
     * A #[DonutCache] child never gets an ETag and a non-cached child may name its data with a
     * Surrogate-Key of its own: a #[Cacheable] parent takes either key as the child's, as a donut page does.
     */
    public function testPurgingAChildThatCarriesOnlyASurrogateKeyInvalidatesTheParent(): void
    {
        $this->resource->get('page://self/dep/parent-of-keyed-children');
        $this->assertInstanceOf(ResourceState::class, $this->repository->get(new Uri('page://self/dep/parent-of-keyed-children')));

        $this->repository->purge(new Uri('page://self/dep/donut-cache-child'));

        $this->assertNull($this->repository->get(new Uri('page://self/dep/parent-of-keyed-children')));
    }

    public function testInvalidatingTheKeyANonCachedChildNamesInvalidatesTheParent(): void
    {
        $this->resource->get('page://self/dep/parent-of-keyed-children');
        $this->assertInstanceOf(ResourceState::class, $this->repository->get(new Uri('page://self/dep/parent-of-keyed-children')));

        $this->storage->invalidateTags(['keyed-non-cacheable-child-data']);

        $this->assertNull($this->repository->get(new Uri('page://self/dep/parent-of-keyed-children')));
    }

    public function testAChildWithNeitherKeyIsADependency(): void
    {
        $this->resource->get('page://self/dep/parent-of-non-cacheable');
        $tree = $this->flushAndValidate($this->logger);

        $this->assertSame([], self::skippedChildrenOf($tree, 'page://self/dep/parent-of-non-cacheable'));
        $edges = self::eventContextsJsonOf($tree, 'depends_on');
        $this->assertCount(1, $edges);
        $this->assertStringContainsString('"child":"page://self/dep/non-cacheable-child"', $edges[0]);
    }

    public function testDestroyByChild(): void
    {
        $this->resource->get('page://self/dep/level-one');
        $one1 = $this->repository->get(new Uri('page://self/dep/level-one'));
        $this->assertInstanceOf(ResourceState::class, $one1);
        $etag1 = $one1->headers[Header::ETAG];
        // destroy by child
        $this->repository->purge(new Uri('page://self/dep/level-two'));
        $one2 = $this->repository->get(new Uri('page://self/dep/level-one'));
        $this->assertNull($one2);
        $this->assertNull($this->storage->validatedEntry($etag1));
    }

    public function testDestroyByGrandChild(): void
    {
        $this->resource->get('page://self/dep/level-one');
        $etags = [];
        foreach (['level-one', 'level-two', 'level-three'] as $level) {
            $state = $this->repository->get(new Uri('page://self/dep/' . $level));
            $this->assertInstanceOf(ResourceState::class, $state);
            $etags[$level] = $state->headers[Header::ETAG];
            $this->assertNotNull($this->storage->validatedEntry($etags[$level]), $level);
        }

        $this->repository->purge(new Uri('page://self/dep/level-three'));

        $this->assertNull($this->repository->get(new Uri('page://self/dep/level-one')));
        foreach ($etags as $level => $etag) {
            $this->assertNull($this->storage->validatedEntry($etag), $level);
        }
    }

    /**
     * The same grandchild cascade as testDestroyByGrandChild, but driven by a write
     * command instead of a manual purge: writing level-three busts it and, via the
     * surrogate-key tags, its parents. The written resource is refreshed right away by
     * the command's GET, so only the parents are left cold. This pins the command-driven
     * invalidation flow demonstrated in demo/run-dependency.php.
     */
    public function testWriteToGrandChildCascadesInvalidation(): void
    {
        $this->resource->get('page://self/dep/level-one');
        $one1 = $this->repository->get(new Uri('page://self/dep/level-one'));
        $this->assertInstanceOf(ResourceState::class, $one1);
        $etag1 = $one1->headers[Header::ETAG];
        $this->resource->put('page://self/dep/level-three');
        $this->assertNull($this->repository->get(new Uri('page://self/dep/level-one')));
        $this->assertNull($this->repository->get(new Uri('page://self/dep/level-two')));
        // The written resource is purged and refreshed right away by the command's GET, so
        // unlike its parents it is cached again right after the write, validator included.
        $three = $this->repository->get(new Uri('page://self/dep/level-three'));
        $this->assertInstanceOf(ResourceState::class, $three);
        $this->assertNotNull($this->storage->validatedEntry($three->headers[Header::ETAG]));
        $this->assertNull($this->storage->validatedEntry($etag1));
    }

    /** A miss writes where nothing is stored: it replaces no entry, so it purges no key */
    public function testAMissPurgesNoKey(): void
    {
        $this->resource->get('page://self/dep/level-one');

        $this->assertInstanceOf(ResourceState::class, $this->repository->get(new Uri('page://self/dep/level-three')));
        $this->assertSame([], $this->purger->tags);
    }

    /** A put() over a stored entry drops what was built from the entry it replaces */
    public function testAPutOverAStoredChildDropsItsParents(): void
    {
        $this->resource->get('page://self/dep/level-one');
        $child = $this->resource->get('page://self/dep/level-three');

        $this->assertTrue($this->repository->put($child));

        $this->assertNull($this->repository->get(new Uri('page://self/dep/level-one')));
        $this->assertNull($this->repository->get(new Uri('page://self/dep/level-two')));
        $this->assertInstanceOf(ResourceState::class, $this->repository->get(new Uri('page://self/dep/level-three')));
        $this->assertSame([(new UriTag(new CacheIdentityFactory(new GlobalServerContext())))(new Uri('page://self/dep/level-three'))], $this->purger->tags);
    }

    /**
     * Test that resources in unrelated dependency chains are independent.
     *
     * Structure:
     * - Chain A: LevelOne -> LevelTwo -> LevelThree
     * - Chain B: ChildC (completely independent)
     *
     * Purging LevelThree should invalidate LevelOne and LevelTwo but NOT ChildC.
     */
    public function testUnrelatedResourcesAreIndependent(): void
    {
        // Access both chains independently
        $this->resource->get('page://self/dep/level-one');
        $this->resource->get('page://self/dep/child-c');

        $levelOne = $this->repository->get(new Uri('page://self/dep/level-one'));
        $childC = $this->repository->get(new Uri('page://self/dep/child-c'));
        $this->assertInstanceOf(ResourceState::class, $levelOne);
        $this->assertInstanceOf(ResourceState::class, $childC);

        // Capture ETags before purge
        $etagLevelOne = $levelOne->headers[Header::ETAG];
        $etagChildC = $childC->headers[Header::ETAG];

        // Purge LevelThree (in Chain A)
        $this->repository->purge(new Uri('page://self/dep/level-three'));

        // LevelOne should be invalidated (it depends on LevelThree via LevelTwo)
        $this->assertNull($this->repository->get(new Uri('page://self/dep/level-one')));
        $this->assertNull($this->storage->validatedEntry($etagLevelOne));

        // ChildC should still be cached (completely unrelated chain)
        $childCAfterPurge = $this->repository->get(new Uri('page://self/dep/child-c'));
        $this->assertInstanceOf(ResourceState::class, $childCAfterPurge);
        $this->assertNotNull($this->storage->validatedEntry($etagChildC));
    }

    /** The edge sees only tags, so a purge reaches a page iff its tag is among the keys the page advertised in Surrogate-Key */
    public function testCommandPurgeSendsTheKeyTheDependentPageAdvertised(): void
    {
        $levelOne = $this->resource->get('page://self/dep/level-one');
        $levelThreeTag = (new UriTag(new CacheIdentityFactory(new GlobalServerContext())))(new Uri('page://self/dep/level-three'));
        $childCTag = (new UriTag(new CacheIdentityFactory(new GlobalServerContext())))(new Uri('page://self/dep/child-c'));
        $this->assertContains($levelThreeTag, explode(' ', $levelOne->headers[Header::SURROGATE_KEY]), 'level-one told the CDN it depends on level-three');
        $this->purger->tags = [];

        $this->resource->put('page://self/dep/level-three');

        $purgedKeys = array_merge(...array_map(static fn (string $tags): array => explode(' ', $tags), $this->purger->tags));
        $this->assertContains($levelThreeTag, $purgedKeys, 'the write purges the key level-one advertised');
        $this->assertNotContains($childCTag, $purgedKeys, 'and not the unrelated page\'s');
    }

    /**
     * Test that purging a child invalidates all parents that depend on it.
     *
     * Structure: ParentA and ParentB both embed ChildC
     * Purging ChildC should invalidate both ParentA and ParentB.
     */
    public function testMultipleParentsDependOnSameChild(): void
    {
        // Access both parents (which both embed ChildC)
        $this->resource->get('page://self/dep/parent-a');
        $this->resource->get('page://self/dep/parent-b');

        $parentA = $this->repository->get(new Uri('page://self/dep/parent-a'));
        $parentB = $this->repository->get(new Uri('page://self/dep/parent-b'));
        $this->assertInstanceOf(ResourceState::class, $parentA);
        $this->assertInstanceOf(ResourceState::class, $parentB);

        // Capture ETags before purge
        $etagA = $parentA->headers[Header::ETAG];
        $etagB = $parentB->headers[Header::ETAG];

        // Purge the shared child
        $this->repository->purge(new Uri('page://self/dep/child-c'));

        // Both parents should be invalidated
        $this->assertNull($this->repository->get(new Uri('page://self/dep/parent-a')));
        $this->assertNull($this->repository->get(new Uri('page://self/dep/parent-b')));

        // ETags should also be invalidated
        $this->assertNull($this->storage->validatedEntry($etagA));
        $this->assertNull($this->storage->validatedEntry($etagB));
    }

    /**
     * A non-Cacheable child carries neither an ETag nor a Surrogate-Key, yet it has a key: the parent's stored state
     * carries the child's URI tag, and a purge of the child reaches the parent.
     */
    public function testNonCacheableChildContributesSurrogateKey(): void
    {
        $this->resource->get('page://self/dep/parent-of-non-cacheable');

        $parent = $this->repository->get(new Uri('page://self/dep/parent-of-non-cacheable'));
        $this->assertInstanceOf(ResourceState::class, $parent);

        $childTag = (new UriTag(new CacheIdentityFactory(new GlobalServerContext())))(new Uri('page://self/dep/non-cacheable-child'));
        $surrogateKey = $parent->headers[Header::SURROGATE_KEY] ?? '';
        $this->assertStringContainsString($childTag, $surrogateKey);

        $this->repository->purge(new Uri('page://self/dep/non-cacheable-child'));
        $this->assertNull($this->repository->get(new Uri('page://self/dep/parent-of-non-cacheable')));
    }

    /**
     * A child without an ETag or Surrogate-Key must not end the walk over its siblings
     *
     * ParentOfMixed embeds the non-cacheable child first. If skipping it stopped the walk,
     * the cacheable sibling behind it would never register as a dependency and its purge
     * would leave this page serving content built from the purged child - the lost
     * dependency this package shipped as a bug once already.
     */
    public function testDependencySurvivesANonCacheableSiblingInFront(): void
    {
        $this->resource->get('page://self/dep/parent-of-mixed');
        $this->assertInstanceOf(ResourceState::class, $this->repository->get(new Uri('page://self/dep/parent-of-mixed')));

        $this->repository->purge(new Uri('page://self/dep/child-c'));

        $this->assertNull($this->repository->get(new Uri('page://self/dep/parent-of-mixed')));
    }

    public function testHalEmbeddedChildAddsChildSurrogateKeyToParent(): void
    {
        $module = ModuleFactory::getInstance('FakeVendor\HelloWorld');
        $module->override(new HalModule());
        $injector = new Injector($module, __DIR__ . '/tmp');
        $resource = $injector->getInstance(ResourceInterface::class);
        $repository = $injector->getInstance(QueryRepositoryInterface::class);

        $resource->get('page://self/hal/parent-resource');

        $parent = $repository->get(new Uri('page://self/hal/parent-resource'));
        $this->assertInstanceOf(ResourceState::class, $parent);
        $childTag = (new UriTag(new CacheIdentityFactory(new GlobalServerContext())))(new Uri('page://self/hal/child'));

        $this->assertStringContainsString($childTag, $parent->headers[Header::SURROGATE_KEY] ?? '');
    }

    /**
     * depends() no longer unsets the child's own Surrogate-Key: a child that is both a
     * material and a hole must keep its own key for its own independent cache entry
     * (DonutMaterialDependencyTest covers that end to end). Repeated calls for the same
     * child must not duplicate the parent's tags either.
     */
    public function testDependsLeavesTheChildsOwnKeyIntactAndDedupesTheParent(): void
    {
        $uriTag = new UriTag(new CacheIdentityFactory(new GlobalServerContext()));
        $dependency = new CacheDependency(new CacheTags($uriTag, new BaseUriTag($uriTag, $this->injector->getInstance(CacheIdentityFactory::class)), $this->injector->getInstance(CacheIdentityFactory::class)), new NullSemanticLogger());

        $parent = new class extends ResourceObject {
        };
        $parent->uri = new Uri('page://self/dep/unit-parent');

        $child = new class extends ResourceObject {
        };
        $child->uri = new Uri('page://self/dep/unit-child');
        $child->headers[Header::SURROGATE_KEY] = 'unit-child-key';

        $dependency->depends($parent, $child);
        $dependency->depends($parent, $child);

        $this->assertSame('unit-child-key', $child->headers[Header::SURROGATE_KEY], "depends() must not erase the child's own key");

        $parentTags = explode(' ', $parent->headers[Header::SURROGATE_KEY]);
        $this->assertContains($uriTag($child->uri), $parentTags);
        $this->assertContains('unit-child-key', $parentTags);
        $this->assertSame(array_values(array_unique($parentTags)), $parentTags, 'a repeated depends() call for the same child does not duplicate the parent tags');
    }

    /**
     * A #[DonutCache] child declares no key of its own, so its Surrogate-Key equals its
     * own URI tag - the one case where the logged edge's childTags must still be deduped.
     */
    public function testDependsOnChildTagsHaveNoDuplicateWhenTheChildsOwnKeyEqualsItsUriTag(): void
    {
        $uriTag = new UriTag(new CacheIdentityFactory(new GlobalServerContext()));
        $logger = new SemanticLogger();
        $identityFactory = $this->injector->getInstance(CacheIdentityFactory::class);
        $dependency = new CacheDependency(new CacheTags($uriTag, new BaseUriTag($uriTag, $identityFactory), $identityFactory), $logger);

        $parent = new class extends ResourceObject {
        };
        $parent->uri = new Uri('page://self/dep/unit-dup-parent');

        $child = new class extends ResourceObject {
        };
        $child->uri = new Uri('page://self/dep/unit-dup-child');
        $child->headers[Header::SURROGATE_KEY] = $uriTag($child->uri);

        $dependency->depends($parent, $child);

        $tree = $this->flushAndValidate($logger);
        $edges = self::eventContextsJsonOf($tree, 'depends_on');
        $this->assertCount(1, $edges);
        $context = json_decode($edges[0], true);
        assert(is_array($context));
        $childTags = $context['childTags'];
        $this->assertSame([$uriTag($child->uri), (new BaseUriTag($uriTag, $this->injector->getInstance(CacheIdentityFactory::class)))($child)], $childTags);
    }
}
