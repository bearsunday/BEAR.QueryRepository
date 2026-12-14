<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\QueryRepository\Cdn\AkamaiModule;
use BEAR\QueryRepository\Exception\CacheStoreException;
use BEAR\QueryRepository\Exception\TemplateLacksRequiredParameter;
use BEAR\QueryRepository\Internal\CacheIdentityFactory;
use BEAR\QueryRepository\Internal\GlobalServerContext;
use BEAR\RepositoryModule\Annotation\CacheLog;
use BEAR\Resource\AssistedWebContextParam;
use BEAR\Resource\Method;
use BEAR\Resource\ResourceInterface;
use BEAR\Resource\Uri;
use Error;
use FakeVendor\HelloWorld\Resource\App\Transitive\BodyParent;
use FakeVendor\HelloWorld\Resource\App\Transitive\C;
use FakeVendor\HelloWorld\Resource\App\Transitive\DonutChild;
use FakeVendor\HelloWorld\Resource\App\Transitive\DonutParent;
use FakeVendor\HelloWorld\Resource\App\Transitive\PagedTop;
use FakeVendor\HelloWorld\Resource\App\Transitive\PrivateA;
use FakeVendor\HelloWorld\Resource\App\Transitive\PrivateB;
use FakeVendor\HelloWorld\Resource\App\Transitive\QueryOrderParent;
use FakeVendor\HelloWorld\Resource\App\Transitive\SelfEmbed;
use FakeVendor\HelloWorld\Resource\App\Transitive\ThrowMid;
use Koriym\SemanticLogger\SemanticLoggerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ray\Di\Injector;
use RuntimeException;

use function explode;
use function json_encode;
use function restore_error_handler;
use function set_error_handler;

use const E_USER_WARNING;
use const JSON_UNESCAPED_SLASHES;

/** A resource that #[DependsOn] a URI also depends on what that URI depends on */
class TransitiveDependsOnTest extends TestCase
{
    use SemanticLogTreeTrait;

    private ResourceInterface $resource;
    private QueryRepositoryInterface $repository;
    private ResourceStorageInterface $storage;
    private SemanticLoggerInterface $logger;

    protected function setUp(): void
    {
        $injector = new Injector(ModuleFactory::getInstance('FakeVendor\HelloWorld'), __DIR__ . '/tmp');
        $this->repository = $injector->getInstance(QueryRepositoryInterface::class);
        $this->resource = $injector->getInstance(ResourceInterface::class);
        $this->storage = $injector->getInstance(ResourceStorageInterface::class);
        $this->logger = $injector->getInstance(SemanticLoggerInterface::class, CacheLog::class);
        C::$runs = 0;
        BodyParent::$runs = 0;
        QueryOrderParent::$runs = 0;
        SelfEmbed::$runs = 0;
        PrivateA::$runs = 0;
        PrivateB::$runs = 0;
        DonutParent::$runs = 0;
        DonutChild::$runs = 0;

        parent::setUp();
    }

    /** @return array<string, array{0: list<string>, 1: string, 2: string, 3: string}> the URIs read in order, the one checked, a write it depends on, a write it does not */
    public static function chainProvider(): array
    {
        $t = 'app://self/transitive';

        return [
            'a -> b -> c' => [["{$t}/c?id=1", "{$t}/b?id=1", "{$t}/a?id=1"], "{$t}/a?id=1", "{$t}/c?id=1", "{$t}/c?id=2"],
            'd -> a -> b -> c' => [["{$t}/c?id=1", "{$t}/b?id=1", "{$t}/a?id=1", "{$t}/d?id=1"], "{$t}/d?id=1", "{$t}/c?id=1", "{$t}/c?id=2"],
            'top -> left -> c and top -> right -> b -> c' => [["{$t}/c?id=1", "{$t}/b?id=1", "{$t}/left?id=1", "{$t}/right?id=1", "{$t}/top?id=1"], "{$t}/top?id=1", "{$t}/c?id=1", "{$t}/c?id=2"],
            'x -> y -> x, y -> c' => [["{$t}/c?id=1", "{$t}/y?id=1", "{$t}/x?id=1"], "{$t}/x?id=1", "{$t}/c?id=1", "{$t}/c?id=2"],
            'y -> x -> y, y -> c' => [["{$t}/c?id=1", "{$t}/x?id=1", "{$t}/y?id=1"], "{$t}/y?id=1", "{$t}/c?id=1", "{$t}/c?id=2"],
            'agent-product -> product, which embeds stock -> product' => [["{$t}/product?id=p1", "{$t}/agent-product?id=p1"], "{$t}/agent-product?id=p1", "{$t}/stock?id=p1", "{$t}/stock?id=p2"],
            'products under key: -> product, which embeds stock' => [["{$t}/product?id=p1", "{$t}/product?id=p2", "{$t}/products"], "{$t}/products", "{$t}/stock?id=p2", "{$t}/stock?id=p3"],
            'rows under key: -> b -> c' => [["{$t}/b?id=1", "{$t}/b?id=2", "{$t}/rows"], "{$t}/rows", "{$t}/c?id=2", "{$t}/c?id=3"],
            '{codes*} -> b -> c' => [["{$t}/b?id=1", "{$t}/b?id=2", "{$t}/codes"], "{$t}/codes", "{$t}/c?id=2", "{$t}/c?id=3"],
            'body-top -> body-mid -> c named by its body' => [["{$t}/body-mid?id=1", "{$t}/body-top?id=1"], "{$t}/body-top?id=1", "{$t}/c?id=c-1", "{$t}/c?id=1"],
            'input-field -> c named by a field of its #[Input]' => [["{$t}/input-field?id=1"], "{$t}/input-field?id=1", "{$t}/c?id=1", "{$t}/c?id=2"],
        ];
    }

    /** @param list<string> $reads */
    #[DataProvider('chainProvider')]
    public function testAWriteToADependencyOfADependencyInvalidatesTheResource(array $reads, string $uri, string $write, string $other): void
    {
        foreach ($reads as $read) {
            $this->resource->get($read);
        }

        $this->assertTrue($this->isStored($uri));

        $this->repository->purge(new Uri($other));
        $this->assertTrue($this->isStored($uri), "a write to {$other} must not invalidate {$uri}");

        $this->repository->purge(new Uri($write));
        $this->assertFalse($this->isStored($uri), "a write to {$write} must invalidate {$uri}");
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function unstoredProvider(): array
    {
        $t = 'app://self/transitive';

        return [
            'a -> b -> c' => ["{$t}/a?id=1", "{$t}/c?id=1"],
            'd -> a -> b -> c' => ["{$t}/d?id=1", "{$t}/c?id=1"],
            'x -> y -> x, y -> c' => ["{$t}/x?id=1", "{$t}/c?id=1"],
            'rows under key: -> b -> c' => ["{$t}/rows", "{$t}/c?id=2"],
            'agent-product -> product, which embeds stock' => ["{$t}/agent-product?id=p1", "{$t}/stock?id=p1"],
            'products under key: -> product, which embeds stock' => ["{$t}/products", "{$t}/stock?id=p2"],
            'twins -> page twin -> c, next to an app twin of the same tag' => ["{$t}/twins", "{$t}/c?id=page"],
            'twins -> app twin -> c, next to a page twin of the same tag' => ["{$t}/twins", "{$t}/c?id=app"],
            'embeds-top -> embeds, whose last embed under a rel is c' => ["{$t}/embeds-top", "{$t}/c?id=last"],
            'embeds-top -> embeds, whose second _self is c' => ["{$t}/embeds-top", "{$t}/c?id=self-2"],
        ];
    }

    /** @return array<string, array{0: string, 1: string, 2: string, 3: bool}> the resource, its dependency that names what it depends on from its body, a write reached through that dependency, whether the dependency is #[Cacheable] */
    public static function bodyProvider(): array
    {
        $t = 'app://self/transitive';

        return [
            'catalog -> products under key: -> product, which embeds stock' => ["{$t}/catalog", "{$t}/products", "{$t}/stock?id=p2", true],
            'body-top -> body-mid -> c named by its body' => ["{$t}/body-top?id=1", "{$t}/body-mid?id=1", "{$t}/c?id=c-1", true],
            'plain-top -> plain-mid, not cached, -> c named by its body' => ["{$t}/plain-top?id=1", "{$t}/plain-mid?id=1", "{$t}/c?id=plain-1", false],
            'body-x -> body-y -> body-x, body-y -> c, each named by the body' => ["{$t}/body-x?id=1", "{$t}/body-y?id=1", "{$t}/c?id=cycle-1", true],
            'param-top -> param-mid, not cached, whose embed takes its id from a #[ResourceParam]' => ["{$t}/param-top?id=1", "{$t}/param-mid?id=1", "{$t}/param-leaf?id=leaf-1", false],
            'cached-param-top -> cached-param-mid, whose embed takes its id from a #[ResourceParam]' => ["{$t}/cached-param-top?id=1", "{$t}/cached-param-mid?id=1", "{$t}/param-leaf?id=leaf-1", true],
            'initial-body-top -> initial-body-mid, whose body starts by naming another c' => ["{$t}/initial-body-top?id=1", "{$t}/initial-body-mid?id=1", "{$t}/c?id=initial-1", false],
            'add-query-top -> add-query-mid, whose onGet() adds the id of the c it embeds' => ["{$t}/add-query-top?id=1", "{$t}/add-query-mid?id=1", "{$t}/c?id=added-1", false],
            'input-top -> input-mid, whose onGet() takes an #[Input]' => ["{$t}/input-top?id=1", "{$t}/input-mid?id=1", "{$t}/c?id=input-1", false],
        ];
    }

    /** @return array<string, array{0: string}> */
    public static function resourceParamProvider(): array
    {
        $t = 'app://self/transitive';

        return [
            'param-top -> param-mid, run for its body' => ["{$t}/param-top?id=1"],
            'cached-param-top -> cached-param-mid, stored by its run' => ["{$t}/cached-param-top?id=1"],
            'param-plain-top -> param-plain-mid, read from its query' => ["{$t}/param-plain-top?id=1"],
        ];
    }

    #[DataProvider('resourceParamProvider')]
    public function testAWriteToWhatADependencyReadsThroughItsResourceParamInvalidatesTheResource(string $uri): void
    {
        $this->resource->get($uri);
        $this->assertTrue($this->isStored($uri));

        $this->repository->purge(new Uri('app://self/transitive/param-source?id=2'));
        $this->assertTrue($this->isStored($uri));

        $this->repository->purge(new Uri('app://self/transitive/param-source?id=1'));
        $this->assertFalse($this->isStored($uri));
    }

    /** @return array<string, array{0: string}> */
    public static function sourceDependencyProvider(): array
    {
        $t = 'app://self/transitive';

        return [
            'dependent-source-reader reads dependent-source' => ["{$t}/dependent-source-reader?id=1"],
            'dependent-source-top -> dependent-source-plain-reader, read from its query' => ["{$t}/dependent-source-top?id=1"],
        ];
    }

    /** dependent-source is not cached: what it depends on is read from its declarations */
    #[DataProvider('sourceDependencyProvider')]
    public function testAWriteToWhatAResourceParamSourceDependsOnInvalidatesTheResource(string $uri): void
    {
        $this->resource->get($uri);
        $this->assertTrue($this->isStored($uri));

        $this->repository->purge(new Uri('app://self/transitive/param-leaf?id=leaf-2'));
        $this->assertTrue($this->isStored($uri));

        $this->repository->purge(new Uri('app://self/transitive/param-leaf?id=leaf-1'));
        $this->assertFalse($this->isStored($uri));
    }

    /** @return array<string, array{0: string}> */
    public static function cycleProvider(): array
    {
        $t = 'app://self/transitive';

        return [
            'cycle-top -> cycle-mid, stored by its run' => ["{$t}/cycle-top?id=1"],
            'cycle-plain-top -> cycle-plain-mid, run for its body' => ["{$t}/cycle-plain-top?id=1"],
        ];
    }

    /** The source depends on the mid, which reads it while the mid is run for the top: the source is not stored then */
    #[DataProvider('cycleProvider')]
    public function testAWriteToWhatASourceThatIsNotStoredDependsOnInvalidatesTheResource(string $uri): void
    {
        $this->resource->get($uri);
        $this->assertTrue($this->isStored($uri));

        $this->repository->purge(new Uri('app://self/transitive/c?id=q-2'));
        $this->assertTrue($this->isStored($uri));

        $this->repository->purge(new Uri('app://self/transitive/c?id=q-1'));
        $this->assertFalse($this->isStored($uri));
    }

    /** cycle-source depends on cycle-mid, which is being run when it reads cycle-source */
    public function testAResourceThatDependsOnAResourceBeingRunIsStoredByItsOwnGet(): void
    {
        $source = 'app://self/transitive/cycle-source?id=1';
        $this->resource->get('app://self/transitive/cycle-top?id=1');
        $this->assertFalse($this->isStored($source));

        $this->resource->get($source);
        $this->assertTrue($this->isStored($source));

        $this->repository->purge(new Uri('app://self/transitive/c?id=mid-1'));
        $this->assertFalse($this->isStored($source));
    }

    /** BEAR.Resource keeps no request for a _self embed, and the src of the one in self-param-mid takes a #[ResourceParam] variable */
    public function testAResourceThatDependsOnWhatCannotBeReadIsNotStored(): void
    {
        $uri = 'app://self/transitive/self-param-top?id=1';
        $ro = $this->resource->get($uri);
        $this->assertFalse($this->isStored($uri));
        $this->assertSame('no-store', $ro->headers[Header::CACHE_CONTROL] ?? null);
        $this->assertArrayNotHasKey(Header::SURROGATE_KEY, $ro->headers);
    }

    /** A dependency that is not stored and names what it depends on from its body is run, and stored when it is #[Cacheable] */
    #[DataProvider('bodyProvider')]
    public function testADependencyThatNeedsItsBodyIsRun(string $uri, string $dependency, string $write, bool $cacheable): void
    {
        $this->resource->get($uri);
        $this->assertTrue($this->isStored($uri));
        $this->assertSame($cacheable, $this->isStored($dependency));
        $this->assertSame(0, C::$runs);

        $this->repository->purge(new Uri($write));
        $this->assertFalse($this->isStored($uri));
    }

    /** body-y, run while body-x is stored, reads what body-x depends on from the body body-x returned */
    public function testADependencyOnAResourceBeingStoredIsReadFromItsBody(): void
    {
        $this->resource->get('app://self/transitive/body-cycle-top?id=1');
        $this->assertTrue($this->isStored('app://self/transitive/body-y?id=1'));

        $this->repository->purge(new Uri('app://self/transitive/c?id=x-1'));
        $this->assertFalse($this->isStored('app://self/transitive/body-cycle-top?id=1'));
        $this->assertFalse($this->isStored('app://self/transitive/body-y?id=1'), 'a write to what body-x depends on must invalidate body-y, which depends on body-x');
    }

    /** body-child, embedded while body-parent is stored, reads body-parent from its body, which names nothing under key:; body-parent is not run again */
    public function testAResourceBeingStoredIsNotRunAgain(): void
    {
        $this->resource->get('app://self/transitive/body-parent?id=1');
        $this->assertSame(1, BodyParent::$runs);
        $this->assertTrue($this->isStored('app://self/transitive/body-child?id=1'));

        $this->repository->purge(new Uri('app://self/transitive/c?id=parent-1'));
        $this->assertFalse($this->isStored('app://self/transitive/body-parent?id=1'));
        $this->assertFalse($this->isStored('app://self/transitive/body-child?id=1'));
    }

    /** body-child, collected while body-parent replaces its stored entry, reads body-parent from its body, so the keys of the replaced entry do not come back to body-parent */
    public function testAResourceReplacingItsEntryIsReadFromItsBody(): void
    {
        $uri = 'app://self/transitive/body-parent?id=1';
        $old = $this->resource->newInstance($uri);
        $old->body = ['id' => '1', 'cid' => 'old', 'related' => []];
        $this->repository->put($old);

        $new = $this->resource->newInstance($uri);
        $new->body = ['id' => '1', 'cid' => 'new', 'related' => [], 'child' => $this->resource->newRequest(Method::GET, 'app://self/transitive/body-child?id=1')];
        $this->repository->put($new);

        $this->repository->purge(new Uri('app://self/transitive/c?id=old'));
        $this->assertTrue($this->isStored($uri));
        $this->repository->purge(new Uri('app://self/transitive/c?id=new'));
        $this->assertFalse($this->isStored($uri));
    }

    /** query-order-child depends on query-order-parent?a=1&b=2, the entry query-order-parent?b=2&a=1 is stored as */
    public function testAResourceBeingStoredIsFoundWhateverTheOrderOfItsQuery(): void
    {
        $this->resource->get('app://self/transitive/query-order-parent?b=2&a=1');
        $this->assertSame(1, QueryOrderParent::$runs);
        $this->assertTrue($this->isStored('app://self/transitive/query-order-child?a=1&b=2'));

        $this->repository->purge(new Uri('app://self/transitive/c?id=query-order-1'));
        $this->assertFalse($this->isStored('app://self/transitive/query-order-parent?a=1&b=2'));
        $this->assertFalse($this->isStored('app://self/transitive/query-order-child?a=1&b=2'));
    }

    /** private-a and private-b answer Cache-Control: private, so neither is stored */
    public function testADependencyThatIsNotStoredIsRunOnceForTheEntryBeingStored(): void
    {
        $uri = 'app://self/transitive/private-top?id=1';
        $this->resource->get($uri);
        $this->assertFalse($this->isStored('app://self/transitive/private-a?id=1'));
        $this->assertSame([1, 1], [PrivateA::$runs, PrivateB::$runs]);

        $this->repository->purge(new Uri('app://self/transitive/c?id=private-1'));
        $this->assertFalse($this->isStored($uri));

        $this->resource->get($uri);
        $this->assertSame([2, 2], [PrivateA::$runs, PrivateB::$runs], 'the next GET must run them again');
    }

    /** plain-mid, run and not stored, gives the keys of its response, such as the key it sets itself */
    public function testADependencyThatIsNotStoredGivesTheKeysOfItsResponse(): void
    {
        $uri = 'app://self/transitive/plain-top?id=1';
        $this->resource->get($uri);
        $this->assertTrue($this->isStored($uri));

        $this->storage->invalidateTags(['plain-mid-key']);
        $this->assertFalse($this->isStored($uri));
    }

    /** Neither the entry nor what the walk kept outlives the GET */
    public function testAnExceptionADependencyThrowsFailsTheGetAndLeavesNothingBehind(): void
    {
        $uri = 'app://self/transitive/throw-top?id=1';
        foreach ([1, 2] as $attempt) {
            try {
                $this->resource->get($uri);
                $this->fail("GET {$attempt}: the exception throw-mid throws must fail the GET");
            } catch (RuntimeException $e) {
                $this->assertSame('throw-mid 1', $e->getMessage());
            }
        }

        $this->assertFalse($this->isStored($uri));

        $private = 'app://self/transitive/private-top?id=1';
        $this->resource->get($private);
        $this->repository->purge(new Uri($private));
        $this->resource->get($private);
        $this->assertSame([2, 2], [PrivateA::$runs, PrivateB::$runs], 'the next GETs must run private-a and private-b again');
    }

    public function testAStoreFailureADependencyThrowsDegradesTheGet(): void
    {
        $uri = 'app://self/transitive/throw-top?id=' . ThrowMid::STORE_FAILURE;
        $warnings = [];
        set_error_handler(static function (int $errno, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        }, E_USER_WARNING);
        try {
            $ro = $this->resource->get($uri);
        } finally {
            restore_error_handler();
        }

        $this->assertSame(200, $ro->code);
        $this->assertCount(1, $warnings);
        $this->assertStringStartsWith(CacheStoreException::class . ': throw-mid ' . ThrowMid::STORE_FAILURE, $warnings[0]);
        $this->assertFalse($this->isStored($uri));
    }

    /** Once its donut is stored, donut-mid answers without running onGet(), so the keys stored with the donut are read */
    public function testADependencyWhoseDonutIsStoredGivesTheKeysOfTheDonut(): void
    {
        $uri = 'app://self/transitive/donut-top?id=1';
        $this->resource->get($uri);
        $this->repository->purge(new Uri($uri));
        $this->resource->get($uri);
        $this->assertTrue($this->isStored($uri));

        $this->repository->purge(new Uri('app://self/transitive/c?id=donut-1'));
        $this->assertFalse($this->isStored($uri));
    }

    /** The donut of donut-parent is saved without the tags of donut-child, which it embeds */
    public function testAStoredDonutGivesWhatItEmbeds(): void
    {
        $uri = 'app://self/transitive/donut-parent-top?id=1';
        $this->resource->get('app://self/transitive/donut-parent?id=1');
        $this->resource->get($uri);
        $this->assertSame(1, DonutParent::$runs);
        $this->assertTrue($this->isStored($uri));

        $this->repository->purge(new Uri('app://self/transitive/donut-child?id=1'));
        $this->assertFalse($this->isStored($uri));
    }

    /** The src of what donut-param-mid embeds takes a #[ResourceParam] variable: its stored donut names the URI */
    public function testAStoredDonutGivesWhatItEmbedsThroughAResourceParam(): void
    {
        $uri = 'app://self/transitive/donut-param-top?id=1';
        $this->resource->get('app://self/transitive/donut-param-mid?id=1');
        $this->resource->get($uri);
        $this->assertTrue($this->isStored($uri));

        $this->repository->purge(new Uri('app://self/transitive/param-leaf?id=leaf-2'));
        $this->assertTrue($this->isStored($uri));

        $this->repository->purge(new Uri('app://self/transitive/param-leaf?id=leaf-1'));
        $this->assertFalse($this->isStored($uri));
    }

    /** @return array<string, array{string}> */
    public static function donutCannotBeReadProvider(): array
    {
        return [
            'self-param-page -> self-param-mid' => ['app://self/transitive/self-param-page?id=1'],
            'self-param-hole-page embeds self-param-top' => ['app://self/transitive/self-param-hole-page?id=1'],
        ];
    }

    #[DataProvider('donutCannotBeReadProvider')]
    public function testADonutThatDependsOnWhatCannotBeReadIsNotStored(string $uri): void
    {
        $ro = $this->resource->get($uri);
        $this->assertSame('no-store', $ro->headers[Header::CACHE_CONTROL] ?? null);
        $this->assertFalse($this->isStored($uri));
    }

    /** A purge of c drops the view of self-donut-dep and keeps its donut, from which the _self embed cannot be read */
    public function testADonutRenderedAgainWithAHoleThatDependsOnWhatCannotBeReadIsNotStored(): void
    {
        $uri = 'app://self/transitive/self-donut-page?id=1';
        $this->resource->get($uri);
        $this->assertTrue($this->isStored($uri));

        $this->repository->purge(new Uri('app://self/transitive/c?id=self-1'));
        $ro = $this->resource->get($uri);
        $this->assertSame('no-store', $ro->headers[Header::CACHE_CONTROL] ?? null);
        $this->assertFalse($this->isStored($uri));
    }

    /** donut-child, rendered while the donut of donut-parent is stored, reads donut-parent from its body; donut-parent is not run again */
    public function testAResourceRenderedWhileADonutIsStoredReadsTheDonutFromItsBody(): void
    {
        $this->resource->get('app://self/transitive/donut-parent?id=1');
        $this->assertSame([1, 1], [DonutParent::$runs, DonutChild::$runs]);
        $this->assertTrue($this->isStored('app://self/transitive/donut-child?id=1'));

        $this->repository->purge(new Uri('app://self/transitive/c?id=donut-parent-1'));
        $this->assertFalse($this->isStored('app://self/transitive/donut-child?id=1'));
    }

    /** The stored donut of donut-parent renders donut-child again, which reads the keys of the donut instead of running donut-parent */
    public function testAResourceRenderedFromAStoredDonutReadsTheKeysOfTheDonut(): void
    {
        $parent = 'app://self/transitive/donut-parent?id=1';
        $child = 'app://self/transitive/donut-child?id=1';
        $this->resource->get($parent);
        $this->repository->purge(new Uri($child));
        $this->resource->get($parent);
        $this->assertSame([1, 2], [DonutParent::$runs, DonutChild::$runs]);
        $this->assertTrue($this->isStored($child));

        $this->repository->purge(new Uri('app://self/transitive/c?id=donut-parent-1'));
        $this->assertFalse($this->isStored($child));
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> the URI read, the one stored while it is, and the key the first sets itself */
    public static function beingStoredProvider(): array
    {
        $t = 'app://self/transitive';

        return [
            'body-child, embedded while body-parent is stored' => ["{$t}/body-parent?id=1", "{$t}/body-child?id=1", 'body-parent-key'],
            'donut-child, rendered while the donut of donut-parent is stored' => ["{$t}/donut-parent?id=1", "{$t}/donut-child?id=1", 'donut-parent-key'],
        ];
    }

    #[DataProvider('beingStoredProvider')]
    public function testAResourceBeingStoredGivesTheKeysOfItsResponse(string $uri, string $dependent, string $key): void
    {
        $this->resource->get($uri);
        $this->assertTrue($this->isStored($dependent));

        $this->storage->invalidateTags([$key]);
        $this->assertFalse($this->isStored($dependent));
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> the URI read, the one stored while it is, and a write the first depends on */
    public static function returnedBodyProvider(): array
    {
        $t = 'app://self/transitive';

        return [
            'object-body-child, rendered after object-body-parent rewrites its row' => ["{$t}/object-body-parent?id=1", "{$t}/object-body-child?id=1", "{$t}/c?id=object-1"],
            'generator-y, run while generator-x, which returns a generator, is stored' => ["{$t}/generator-x?id=1", "{$t}/generator-y?id=1", "{$t}/c?id=generator-1"],
        ];
    }

    #[DataProvider('returnedBodyProvider')]
    public function testAResourceBeingStoredIsReadFromTheBodyItReturned(string $uri, string $dependent, string $write): void
    {
        $this->resource->get($uri);
        $this->assertTrue($this->isStored($dependent));

        $this->repository->purge(new Uri($write));
        $this->assertFalse($this->isStored($dependent));
    }

    public function testARequestToTheUriBeingStoredIsReadFromTheBodyItReturned(): void
    {
        $uri = 'app://self/transitive/self-embed?id=1';
        $this->resource->get($uri);
        $this->assertSame(2, SelfEmbed::$runs);
        $this->assertTrue($this->isStored($uri));

        $this->repository->purge(new Uri('app://self/transitive/c?id=self-b'));
        $this->assertFalse($this->isStored($uri));
    }

    /** BEAR.Resource replaces an embed with the next one under the same rel */
    public function testAnEmbedReplacedUnderItsRelIsNotADependency(): void
    {
        $uri = 'app://self/transitive/embeds-top';
        $this->resource->get($uri);

        $this->repository->purge(new Uri('app://self/transitive/c?id=first'));
        $this->assertTrue($this->isStored($uri));
    }

    /** A dependency that is not stored is read from what its #[DependsOn] and #[Embed] name from its query, without running it */
    #[DataProvider('unstoredProvider')]
    public function testADependencyThatIsNotStoredIsReadFromItsDeclarations(string $uri, string $write): void
    {
        $this->resource->get($uri);
        $this->assertTrue($this->isStored($uri));
        $this->assertSame(0, C::$runs);

        $this->repository->purge(new Uri($write));
        $this->assertFalse($this->isStored($uri));
    }

    /** getless, a resource with no onGet(), adds its own tag */
    public function testADependencyWithoutOnGetAddsItsOwnTag(): void
    {
        $uri = 'app://self/transitive/getless-top?id=1';
        $this->resource->get($uri);
        $this->assertTrue($this->isStored($uri));

        $this->repository->purge(new Uri('app://self/transitive/getless?id=1'));
        $this->assertFalse($this->isStored($uri));
    }

    public function testTheEntryCarriesTheTagsOfEachDependency(): void
    {
        $this->resource->get('app://self/transitive/c?id=1');
        $this->resource->get('app://self/transitive/b?id=1');
        $a = $this->resource->get('app://self/transitive/a?id=1');

        $keys = explode(' ', $a->headers[Header::SURROGATE_KEY] ?? '');
        $this->assertContains($this->tag('app://self/transitive/b?id=1'), $keys);
        $this->assertContains($this->tag('app://self/transitive/c?id=1'), $keys);
    }

    public function testADeclarationLackingARequiredParameterOfItsTargetThrows(): void
    {
        try {
            $this->resource->get('app://self/transitive/paged-top');
            $this->fail('the declaration was not checked');
        } catch (TemplateLacksRequiredParameter $e) {
            $this->assertSame(PagedTop::class . '::onGet', $e->method);
            $this->assertSame("#[DependsOn(uri: 'app://self/transitive/paged')]", $e->declaration);
            $this->assertSame(['page'], $e->missing);
        }
    }

    /** @return iterable<string, array{string, array<string, string>}> */
    public static function cookieProvider(): iterable
    {
        yield 'a URI without the cookie name, with the cookie' => ['app://self/transitive/cookie-top?id=1', ['tok' => 't']];
        yield 'a URI without the cookie name, without it' => ['app://self/transitive/cookie-top?id=1', []];
        yield 'the cookie name in the query, with the cookie' => ['app://self/transitive/cookie-query-top', ['tok' => 't']];
        yield 'the cookie name in the query, without it' => ['app://self/transitive/cookie-query-top', []];
        yield 'a default, with the cookie' => ['app://self/transitive/default-cookie-top', ['tok' => 't']];
        yield 'a default, without it' => ['app://self/transitive/default-cookie-top', []];
    }

    /**
     * What a resource reading a cookie names depends on the cookie of each request, whatever its URI or default holds
     *
     * @param array<string, string> $cookie
     */
    #[DataProvider('cookieProvider')]
    public function testAResourceThatDependsOnAResourceReadingACookieIsNotStored(string $uri, array $cookie): void
    {
        AssistedWebContextParam::setSuperGlobalsOnlyForTestingPurpose(['_COOKIE' => $cookie]);
        try {
            $ro = $this->resource->get($uri);
        } finally {
            AssistedWebContextParam::setSuperGlobalsOnlyForTestingPurpose([]);
        }

        $this->assertFalse($this->isStored($uri));
        $this->assertSame('no-store', $ro->headers[Header::CACHE_CONTROL] ?? null);
    }

    /** A stored entry of a resource reading a cookie holds what the cookie of the request that stored it names */
    public function testAResourceThatDependsOnAStoredResourceReadingACookieIsNotStored(): void
    {
        $dependency = 'app://self/transitive/stored-cookie-mid';
        $this->resource->get($dependency);
        $this->assertTrue($this->isStored($dependency));

        $uri = 'app://self/transitive/stored-cookie-top';
        $ro = $this->resource->get($uri);
        $this->assertFalse($this->isStored($uri));
        $this->assertSame('no-store', $ro->headers[Header::CACHE_CONTROL] ?? null);
    }

    public function testAResourceThatDependsOnAResourceWhoseConstructorThrowsIsNotStored(): void
    {
        $uri = 'app://self/transitive/guarded-top';
        $ro = $this->resource->get($uri);
        $this->assertSame(200, $ro->code);
        $this->assertFalse($this->isStored($uri));
        $this->assertSame('no-store', $ro->headers[Header::CACHE_CONTROL] ?? null);
    }

    /** @return array<string, array{string}> */
    public static function lackingProvider(): array
    {
        return [
            'an exploded query' => ['app://self/transitive/lacking-list-top'],
            'a reserved expansion' => ['app://self/transitive/lacking-path-top'],
        ];
    }

    #[DataProvider('lackingProvider')]
    public function testAResourceThatDependsOnAUriLackingARequiredParameterIsNotStored(string $uri): void
    {
        $ro = $this->resource->get($uri);
        $this->assertSame(200, $ro->code);
        $this->assertFalse($this->isStored($uri));
        $this->assertSame('no-store', $ro->headers[Header::CACHE_CONTROL] ?? null);
    }

    /** @return array<string, array{string}> */
    public static function brokenProvider(): array
    {
        return [
            'a template checked when it is read' => ['app://self/transitive/broken-top'],
            'a template whose keys come with each request' => ['app://self/transitive/broken-list-top'],
        ];
    }

    #[DataProvider('brokenProvider')]
    public function testAnErrorFromTheConstructorOfADependencyPropagates(string $uri): void
    {
        $this->expectException(Error::class);
        $this->expectExceptionMessage('broken-mid');
        $this->resource->get($uri);
    }

    /** error-mid names c from a body its 404 does not hold */
    public function testADependencyThatAnswersAClientErrorNamesNothing(): void
    {
        $uri = 'app://self/transitive/error-top?id=1';
        $this->resource->get($uri);
        $this->assertTrue($this->isStored($uri));

        $this->repository->purge(new Uri('app://self/transitive/error-mid?id=1'));
        $this->assertFalse($this->isStored($uri));
    }

    /** missing-mid is read from its query without running it */
    public function testAnEmbedOfAUriWithNoResourceNamesNothingFurther(): void
    {
        $uri = 'app://self/transitive/missing-top';
        $this->resource->get($uri);
        $this->assertTrue($this->isStored($uri));

        $this->repository->purge(new Uri('app://self/transitive/missing-mid'));
        $this->assertFalse($this->isStored($uri));
    }

    /** unavailable-mid names c from a body its 503 does not hold */
    public function testAResourceThatDependsOnAServerErrorIsNotStored(): void
    {
        $uri = 'app://self/transitive/unavailable-top?id=1';
        $ro = $this->resource->get($uri);
        $this->assertFalse($this->isStored($uri));
        $this->assertSame('no-store', $ro->headers[Header::CACHE_CONTROL] ?? null);
    }

    /** A purge of a URI reaches its entries with any defaulted parameter, so it reaches what depends on one of them */
    public function testAPurgeReachesWhatDependsOnTheUriWithADefaultedParameter(): void
    {
        $uri = 'app://self/transitive/variant-top?id=1';
        $this->resource->get($uri);
        $this->assertTrue($this->isStored($uri));

        $this->repository->purge(new Uri('app://self/optional-param?id=1'));
        $this->assertFalse($this->isStored($uri));
    }

    /** AkamaiModule stores the keys of a page under Edge-Cache-Tag */
    public function testAStoredPageGivesItsKeysUnderAkamai(): void
    {
        $module = ModuleFactory::getInstance('FakeVendor\HelloWorld');
        $module->override(new AkamaiModule());
        $injector = new Injector($module, __DIR__ . '/tmp');
        $resource = $injector->getInstance(ResourceInterface::class);
        $repository = $injector->getInstance(QueryRepositoryInterface::class);
        $uri = new Uri('app://self/transitive/page-top?id=1');
        $resource->get('page://self/transitive/keyed?id=1');
        $resource->get((string) $uri);
        $this->assertNotNull($repository->get($uri));

        $repository->purge(new Uri('app://self/transitive/c?id=keyed-1'));
        $this->assertNull($repository->get($uri));
    }

    /** @return iterable<string, array{string, string, string}> the URI read, the dependency that cannot be read and why */
    public static function notReadProvider(): iterable
    {
        $t = 'app://self/transitive';

        yield 'its constructor throws' => ["{$t}/guarded-top", "{$t}/guarded-mid", 'RuntimeException: no signed-in user'];
        yield 'it reads the web context' => ["{$t}/cookie-top?id=1", "{$t}/cookie-mid", 'its onGet() reads the web context'];
        yield 'an #[Embed] only its onGet() names' => ["{$t}/self-param-top?id=1", "{$t}/self-param-mid?id=1", 'only its onGet() can name what an #[Embed] requests'];
        yield 'a donut whose #[Embed] only its onGet() names' => ["{$t}/self-param-page?id=1", "{$t}/self-param-mid?id=1", 'only its onGet() can name what an #[Embed] requests'];
        yield 'its query lacks a required parameter' => ["{$t}/lacking-path-top", "{$t}/paged", "its query lacks 'page'"];
        yield 'it answers a server error' => ["{$t}/unavailable-top?id=1", "{$t}/unavailable-mid?id=1", 'it answered 503'];
    }

    #[DataProvider('notReadProvider')]
    public function testTheDependencyThatCannotBeReadIsLogged(string $uri, string $dependency, string $reason): void
    {
        $this->resource->get($uri);
        $notRead = self::eventContextsJsonOf($this->flushAndValidate($this->logger), 'dependency_not_read');
        $this->assertSame([json_encode(['parent' => $uri, 'dependency' => $dependency, 'reason' => $reason], JSON_UNESCAPED_SLASHES)], $notRead);
    }

    public function testTheDependencyOfAHoleThatCannotBeReadIsLoggedWhenTheDonutIsRenderedAgain(): void
    {
        $uri = 'app://self/transitive/self-donut-page?id=1';
        $this->resource->get($uri);
        $this->repository->purge(new Uri('app://self/transitive/c?id=self-1'));
        $this->logger->flush();

        $this->resource->get($uri);
        $notRead = self::eventContextsJsonOf($this->flushAndValidate($this->logger), 'dependency_not_read');
        $reason = 'only its onGet() can name what an #[Embed] requests';
        $this->assertSame([
            json_encode(['parent' => 'app://self/transitive/self-donut-hole?id=1', 'dependency' => 'app://self/transitive/self-donut-dep?id=1', 'reason' => $reason], JSON_UNESCAPED_SLASHES),
            json_encode(['parent' => $uri, 'dependency' => 'app://self/transitive/self-donut-dep?id=1', 'reason' => $reason], JSON_UNESCAPED_SLASHES),
        ], $notRead);
    }

    public function testTheDependencyOfAResourceReadWhileItIsBeingRunIsLogged(): void
    {
        $this->resource->get('app://self/transitive/run-top?id=1');
        $notRead = self::eventContextsJsonOf($this->flushAndValidate($this->logger), 'dependency_not_read');
        $this->assertSame([json_encode(['parent' => 'app://self/transitive/run-inner?id=1', 'dependency' => 'app://self/transitive/run-mid?id=1', 'reason' => 'it is being run'], JSON_UNESCAPED_SLASHES)], $notRead);
    }

    public function testADonutThatCannotReadItsOwnDependencyNorItsHolesIsLoggedOnce(): void
    {
        $uri = 'app://self/transitive/guarded-hole-page?id=1';
        $this->resource->get($uri);
        $notRead = self::eventContextsJsonOf($this->flushAndValidate($this->logger), 'dependency_not_read');
        $this->assertSame([
            json_encode(['parent' => 'app://self/transitive/self-param-top?id=1', 'dependency' => 'app://self/transitive/self-param-mid?id=1', 'reason' => 'only its onGet() can name what an #[Embed] requests'], JSON_UNESCAPED_SLASHES),
            json_encode(['parent' => $uri, 'dependency' => 'app://self/transitive/guarded-mid', 'reason' => 'RuntimeException: no signed-in user'], JSON_UNESCAPED_SLASHES),
        ], $notRead);
    }

    private function isStored(string $uri): bool
    {
        return $this->repository->get(new Uri($uri)) !== null;
    }

    private function tag(string $uri): string
    {
        return (new UriTag(new CacheIdentityFactory(new GlobalServerContext())))(new Uri($uri));
    }
}
