<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use ArrayIterator;
use BEAR\QueryRepository\Exception\DependsOnNotExpandable;
use BEAR\QueryRepository\Internal\CacheIdentityFactory;
use BEAR\QueryRepository\Internal\GlobalServerContext;
use BEAR\Resource\AbstractUri;
use BEAR\Resource\AssistedWebContextParam;
use BEAR\Resource\ResourceInterface;
use BEAR\Resource\ResourceObject;
use BEAR\Resource\Uri;
use FakeVendor\HelloWorld\Entity\Catalog;
use FakeVendor\HelloWorld\Entity\Ulid;
use FakeVendor\HelloWorld\Resource\App\Rows\Turn;
use Madapaja\TwigModule\TwigModule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ray\Di\AbstractModule;
use Ray\Di\Injector;

use function array_count_values;
use function array_filter;
use function array_map;
use function array_values;
use function dirname;
use function explode;
use function str_starts_with;

/** A write to a URI that #[DependsOn] names invalidates the stored resource and every page that embeds it */
class DependsOnTest extends TestCase
{
    private ResourceInterface $resource;
    private QueryRepositoryInterface $repository;
    private ResourceStorageInterface $storage;

    protected function setUp(): void
    {
        $module = ModuleFactory::getInstance('FakeVendor\HelloWorld');
        $module->override(new TwigModule([dirname(__DIR__) . '/tests/Fake/fake-app/var/templates']));
        $injector = new Injector($module, __DIR__ . '/tmp');
        $this->repository = $injector->getInstance(QueryRepositoryInterface::class);
        $this->resource = $injector->getInstance(ResourceInterface::class);
        $this->storage = $injector->getInstance(ResourceStorageInterface::class);
        Catalog::reset();

        parent::setUp();
    }

    /** @return array<string, array{0: string, 1: bool}> uri, whether the entry is donut-stored */
    public static function shapeProvider(): array
    {
        return [
            'class #[Cacheable]' => ['app://self/rows/ca?channelId=c1', false],
            'class #[CacheableResponse], snake_case query' => ['app://self/rows/cr?channel_id=c1', true],
            'method #[CacheableResponse]' => ['app://self/rows/mr?channelId=c1', true],
            'putStatic() in onGet()' => ['app://self/rows/ps?channelId=c1', true],
        ];
    }

    /** @return array<string, array{0: string, 1: bool, 2: string}> */
    public static function shapeAndTargetProvider(): array
    {
        $cases = [];
        foreach (self::shapeProvider() as $shape => [$uri, $isDonut]) {
            $cases["{$shape}, onGet() argument"] = [$uri, $isDonut, 'app://self/rows/taxonomy?ulid=c1'];
            $cases["{$shape}, row ulid"] = [$uri, $isDonut, 'app://self/rows/article?ulid=a3'];
            $cases["{$shape}, row seriesId"] = [$uri, $isDonut, 'app://self/rows/taxonomy?ulid=s1'];
        }

        return $cases;
    }

    #[DataProvider('shapeAndTargetProvider')]
    public function testAWriteToADeclaredUriInvalidatesTheList(string $uri, bool $isDonut, string $target): void
    {
        $this->resource->get($uri);
        $this->assertTrue($this->isStored($uri, $isDonut));

        $this->resource->put('app://self/rows/article?ulid=a7');
        $this->resource->put('app://self/rows/taxonomy?ulid=c2');
        $this->assertTrue($this->isStored($uri, $isDonut), 'a write to a URI of another channel must not invalidate the list');

        $this->resource->put($target);
        $this->assertFalse($this->isStored($uri, $isDonut));
    }

    /** @return array<string, array{0: string, 1: bool}> */
    public static function pageProvider(): array
    {
        return [
            '#[Cacheable] page' => ['app://self/rows/page-value', false],
            'class #[CacheableResponse] page reading the list' => ['app://self/rows/page-view', true],
            'method #[CacheableResponse] page reading the list' => ['app://self/rows/page-donut', true],
            'method #[CacheableResponse] page reading a list its renderer turns into arrays' => ['app://self/rows/page-flattened-donut', true],
            'page <- mid <- list' => ['app://self/rows/page-chain', false],
            'donut page <- mid <- list' => ['app://self/rows/page-chain-donut', true],
            'page <- outer <- mid <- list' => ['app://self/rows/page-deep-chain', false],
        ];
    }

    /** The declarations of an uncached list reach the page that stores it, through uncached resources in between */
    #[DataProvider('pageProvider')]
    public function testTheDeclarationsOfAnEmbeddedListReachThePage(string $uri, bool $isDonut): void
    {
        foreach (['app://self/rows/taxonomy?ulid=c1', 'app://self/rows/article?ulid=a3'] as $target) {
            $this->resource->get($uri);
            $this->assertTrue($this->isStored($uri, $isDonut));

            $this->resource->put('app://self/rows/article?ulid=a7');
            $this->assertTrue($this->isStored($uri, $isDonut));

            $this->resource->put($target);
            $this->assertFalse($this->isStored($uri, $isDonut), "a write to {$target} must invalidate {$uri}");
        }
    }

    /** A list that runs only as its mid renders is read with that render, so the page's view depends on it */
    public function testAListThatRunsOnlyAsItsMidRendersIsADependencyOfThePageView(): void
    {
        $uri = new Uri('app://self/rows/page-touch-lazy-mid');
        foreach (['app://self/rows/taxonomy?ulid=c1', 'app://self/rows/article?ulid=a3'] as $target) {
            $this->resource->get((string) $uri);
            $this->assertNotNull($this->storage->get($uri));

            $this->resource->put('app://self/rows/article?ulid=a7');
            $this->assertNotNull($this->storage->get($uri));

            $this->resource->put($target);
            $this->assertNull($this->storage->get($uri), "a write to {$target} must invalidate the view");
        }
    }

    /** @return array<string, array{0: string, 1: bool, 2: bool, 3: string}> uri, donut-stored, whether the shelf is stored before the page, the write */
    public static function belowAnUncachedResourceProvider(): array
    {
        $declared = 'app://self/rows/taxonomy?ulid=c1';
        $shelf = 'app://self/rows/shelf';

        return [
            'page, shelf a hit, a URI its list declares' => ['app://self/rows/page-aisle', false, true, $declared],
            'page, shelf a hit, the shelf' => ['app://self/rows/page-aisle', false, true, $shelf],
            'page, shelf a miss, the shelf' => ['app://self/rows/page-aisle', false, false, $shelf],
            'donut page, shelf a hit, a URI its list declares' => ['app://self/rows/page-aisle-donut', true, true, $declared],
            'donut page, shelf a hit, the shelf' => ['app://self/rows/page-aisle-donut', true, true, $shelf],
            'donut page, shelf a miss, the shelf' => ['app://self/rows/page-aisle-donut', true, false, $shelf],
        ];
    }

    /** A cached resource below an uncached one is a dependency of the page, whether the page's GET ran it or read its entry */
    #[DataProvider('belowAnUncachedResourceProvider')]
    public function testAWriteReachesThePageThroughACachedResourceBelowAnUncachedOne(string $uri, bool $isDonut, bool $shelfIsStored, string $write): void
    {
        if ($shelfIsStored) {
            $this->resource->get('app://self/rows/shelf');
        }

        $this->resource->get($uri);
        $this->assertTrue($this->isStored($uri, $isDonut));

        $this->resource->put('app://self/rows/article?ulid=a7');
        $this->assertTrue($this->isStored($uri, $isDonut));

        $this->resource->put($write);
        $this->assertFalse($this->isStored($uri, $isDonut));
    }

    /** Its null body holds no row, so a template the arguments do not fill names nothing and does not fail */
    public function testAListThatAnswers404IsStillADependencyOfItsPage(): void
    {
        $uri = 'app://self/rows/page404';
        $page = $this->resource->get($uri);
        $this->assertTrue($this->isStored($uri, false));
        $this->assertSame([], $this->itemTags($page));

        $this->resource->put('app://self/rows/taxonomy?ulid=c1');
        $this->assertFalse($this->isStored($uri, false));
    }

    public function testAnEmptyListIsStillADependencyOfItsPage(): void
    {
        $uri = 'app://self/rows/page-empty';
        $this->resource->get($uri);
        $this->assertTrue($this->isStored($uri, false));

        $this->resource->put('app://self/rows/taxonomy?ulid=empty');
        $this->assertFalse($this->isStored($uri, false));
    }

    /** Each run of one URI is read on its own: the second returns another article than the first */
    public function testTwoRunsOfOneUriEachReachThePage(): void
    {
        Turn::$turn = 0;
        $uri = 'app://self/rows/page-twice';
        $this->resource->get($uri);
        $this->assertSame(2, Turn::$turn);
        $this->assertTrue($this->isStored($uri, false));

        $this->repository->purge(new Uri('app://self/rows/article?ulid=a2'));
        $this->assertFalse($this->isStored($uri, false));
    }

    public function testTheDeclarationsOfAListRenderedAsAHoleReachThePageHeader(): void
    {
        $page = $this->resource->get('app://self/rows/page-hole');

        $keys = $this->keys($page);
        $this->assertContains($this->tag('app://self/rows/taxonomy?ulid=c1'), $keys);
        $this->assertContains($this->tag('app://self/rows/article?ulid=a3'), $keys);
    }

    /** As #[Link] expands its href from the body, a variable onGet() puts in the body names the URI; one the body lacks is read from the arguments */
    public function testAVariableExpandsFromTheBodyThenFromTheArguments(): void
    {
        $uri = 'app://self/rows/body-declared?articleId=a3';
        $keys = $this->keys($this->resource->get($uri));
        $this->assertContains($this->tag('app://self/rows/taxonomy?ulid=c2'), $keys);
        $this->assertContains($this->tag('app://self/rows/article?ulid=a3'), $keys);

        $this->resource->put('app://self/rows/taxonomy?ulid=c1');
        $this->assertTrue($this->isStored($uri, false), 'a write to another channel must not invalidate the article');

        $this->resource->put('app://self/rows/taxonomy?ulid=c2');
        $this->assertFalse($this->isStored($uri, false));

        $this->resource->get($uri);
        $this->resource->put('app://self/rows/article?ulid=a3');
        $this->assertFalse($this->isStored($uri, false));
    }

    public function testABodyValueTakesPrecedenceOverTheArgument(): void
    {
        $uri = 'app://self/rows/body-over-argument?channelId=news';
        $keys = $this->keys($this->resource->get($uri));
        $this->assertContains($this->tag('app://self/rows/taxonomy?ulid=c1'), $keys);
        $this->assertNotContains($this->tag('app://self/rows/taxonomy?ulid=news'), $keys);

        $this->resource->put('app://self/rows/taxonomy?ulid=c1');
        $this->assertFalse($this->isStored($uri, false));
    }

    /** The query does not hold a value #[ResourceParam] binds, but the body onGet() returns does */
    public function testAVariableBoundByResourceParamExpandsFromTheBody(): void
    {
        $uri = 'app://self/rows/bound-in-body?channelId=c1';
        $keys = $this->keys($this->resource->get($uri));
        $this->assertContains($this->tag('app://self/rows/taxonomy?ulid=bear'), $keys);
        $this->assertNotContains($this->tag('app://self/rows/taxonomy?ulid=c1'), $keys);

        $this->resource->put('app://self/rows/taxonomy?ulid=bear');
        $this->assertFalse($this->isStored($uri, false));
    }

    /** @return array<string, array{0: string, 1: list<int>}> uri, the IDs of the items it is tagged with */
    public static function rowsProvider(): array
    {
        return [
            "array rows under key: 'articles'" => ['app://self/rows/row-list', [1, 2]],
            'a row without the variable among the rows is skipped' => ['app://self/rows/mixed-rows', [1, 2]],
            "object rows in a Traversable under key: 'entries'" => ['app://self/rows/entry-rows', [1, 2]],
            "one object row under key: 'detail'" => ['app://self/rows/detail', [3]],
            'without a key, a body that is one object row' => ['app://self/rows/body-object', [7]],
            'without a key, a body that is an IteratorAggregate of object rows' => ['app://self/rows/body-iterable', [1, 2]],
            'without a key, a body that is a list of array rows' => ['app://self/rows/body-rows', [1, 2]],
            'an empty list of rows' => ['app://self/rows/empty-rows?channelId=c1', []],
            'an empty list of rows under a key, beside an argument of the same name' => ['app://self/rows/category?id=3', []],
            'a row without the variable, beside an argument of the same name, is skipped' => ['app://self/rows/category?id=9', [1, 2]],
            'without a key, an empty body' => ['app://self/rows/empty-body?channelId=c1', []],
            'without a key, a top-level scalar' => ['app://self/rows/top-level-id', [5]],
            'without a key, {?id*} and a top-level list under id' => ['app://self/rows/body-list', [1, 2, 3, 5]],
            'without a key, ?id={ids*} and a top-level list under ids' => ['app://self/rows/renamed-list', [1, 2, 3, 5]],
            'without a key, an empty list' => ['app://self/rows/sparse-list?shape=empty', []],
            'without a key, a list with a null' => ['app://self/rows/sparse-list?shape=null', [1]],
            'without a key, an array under the variable yields to the argument' => ['app://self/rows/nested-user?user=7', [7]],
            'one template without a key and with the empty key' => ['app://self/rows/empty-key', [1, 2]],
        ];
    }

    /**
     * Each row under the key names one URI from its values, as UriTagInterface::fromAssoc() does, and a list under an exploded query
     * variable one per element, as #[Purge] does
     *
     * @param list<int> $ids
     */
    #[DataProvider('rowsProvider')]
    public function testEachRowOrIdNamesOneUri(string $uri, array $ids): void
    {
        $expected = array_map(fn (int $id): string => $this->tag("app://self/rows/item?id={$id}"), $ids);
        $this->assertSame($expected, $this->itemTags($this->resource->get($uri)));
        $this->assertTrue($this->isStored($uri, false));

        $this->resource->put('app://self/rows/item?id=4');
        $this->assertTrue($this->isStored($uri, false), 'a write to an item not in the list must not invalidate it');

        foreach ($ids as $id) {
            $this->resource->get($uri);
            $this->resource->put("app://self/rows/item?id={$id}");
            $this->assertFalse($this->isStored($uri, false));
        }
    }

    /** @return array<string, array{0: string}> */
    public static function constantUriProvider(): array
    {
        return [
            'a list of array rows' => ['app://self/rows/body-rows'],
            'one object' => ['app://self/rows/body-object'],
            'an IteratorAggregate of objects' => ['app://self/rows/body-iterable'],
            'an empty list' => ['app://self/rows/empty-body?channelId=c1'],
            'a page embedding a 404 with a null body' => ['app://self/rows/page404'],
        ];
    }

    /** A URI without a variable is named once whatever the body holds */
    #[DataProvider('constantUriProvider')]
    public function testAUriWithoutAVariableIsNamedWhateverTheBodyHolds(string $uri): void
    {
        $this->assertSame(1, array_count_values($this->keys($this->resource->get($uri)))[$this->tag('app://self/rows/shelf')] ?? 0);
    }

    /** @return array<string, array{0: string, 1: array<array-key, array{id: int}>}> uri, the rows the body holds */
    public static function oneShotBodyProvider(): array
    {
        return [
            'a generator under list keys' => ['app://self/rows/generator-body', [['id' => 1], ['id' => 2]]],
            'a generator under keys of its own' => ['app://self/rows/generator-body?keyed=1', ['a' => ['id' => 1], 'b' => ['id' => 2]]],
        ];
    }

    /**
     * A body that can be read only once is read once for every declaration, and the response holds the same rows and keys
     *
     * @param array<array-key, array{id: int}> $rows
     */
    #[DataProvider('oneShotBodyProvider')]
    public function testABodyThatCanBeReadOnceKeepsItsRowsForEachDeclaration(string $uri, array $rows): void
    {
        $ro = $this->resource->get($uri);
        $this->assertSame([$this->tag('app://self/rows/item?id=1'), $this->tag('app://self/rows/item?id=2')], $this->itemTags($ro));
        $this->assertContains($this->tag('app://self/rows/shelf'), $this->keys($ro));
        $this->assertInstanceOf(ArrayIterator::class, $ro->body);
        $this->assertSame($rows, $ro->body->getArrayCopy());
    }

    /** @return array<string, array{0: string}> */
    public static function oneShotRowsProvider(): array
    {
        return [
            'a generator' => ['app://self/rows/generator-rows'],
            'a generator that yields the same key twice, kept as a list' => ['app://self/rows/generator-repeated-keys'],
        ];
    }

    #[DataProvider('oneShotRowsProvider')]
    public function testRowsUnderAKeyThatCanBeReadOnceStayInTheBody(string $uri): void
    {
        $ro = $this->resource->get($uri);
        $this->assertSame([$this->tag('app://self/rows/item?id=1'), $this->tag('app://self/rows/item?id=2')], $this->itemTags($ro));
        $this->assertIsArray($ro->body);
        $this->assertInstanceOf(ArrayIterator::class, $ro->body['articles']);
        $this->assertSame([['id' => 1], ['id' => 2]], $ro->body['articles']->getArrayCopy());

        $this->resource->put('app://self/rows/item?id=1');
        $this->assertFalse($this->isStored($uri, false));
    }

    /** A variable the row lacks is read from the body's top level, then from the arguments */
    public function testAVariableTheRowLacksIsReadFromTheTopLevelThenTheArguments(): void
    {
        $uri = 'app://self/rows/row-fallback?channelId=c2';
        $keys = $this->keys($this->resource->get($uri));
        $this->assertContains($this->tag('app://self/rows/article?ulid=c1-1'), $keys);
        $this->assertContains($this->tag('app://self/rows/article?ulid=c1-2'), $keys);
        $this->assertContains($this->tag('app://self/rows/article?ulid=c2-1'), $keys);
        $this->assertContains($this->tag('app://self/rows/article?ulid=c2-2'), $keys);

        $this->resource->put('app://self/rows/article?ulid=c2-2');
        $this->assertFalse($this->isStored($uri, false));
    }

    /** @return array<string, array{0: string}> */
    public static function emptyListProvider(): array
    {
        return [
            'under a key' => ['app://self/rows/empty-rows?channelId=c1'],
            'the body itself' => ['app://self/rows/empty-body?channelId=c1'],
        ];
    }

    /** An empty list has no row: a template the arguments fill still names its URI, and one they do not names none */
    #[DataProvider('emptyListProvider')]
    public function testATemplateTheArgumentsFillNamesItsUriBesideAnEmptyList(string $uri): void
    {
        $this->assertContains($this->tag('app://self/rows/taxonomy?ulid=c1'), $this->keys($this->resource->get($uri)));

        $this->resource->put('app://self/rows/taxonomy?ulid=c1');
        $this->assertFalse($this->isStored($uri, false));
    }

    public function testAnArgumentOmittedFromTheQueryExpandsFromItsDefault(): void
    {
        $uri = 'app://self/rows/defaulted';
        $this->resource->get($uri);
        $this->assertTrue($this->isStored($uri, false));

        $this->resource->put('app://self/rows/taxonomy?ulid=c9');
        $this->assertFalse($this->isStored($uri, false));
    }

    public function testANullValueNamesNoUri(): void
    {
        $keys = $this->keys($this->resource->get('app://self/rows/null-values'));

        $this->assertContains($this->tag('app://self/rows/article?ulid=a1'), $keys);
        $this->assertContains($this->tag('app://self/rows/taxonomy?ulid=s1'), $keys);
        $this->assertNotContains($this->tag('app://self/rows/taxonomy'), $keys);
        $this->assertNotContains($this->tag('app://self/rows/taxonomy?ulid='), $keys);
    }

    public function testAStringableValueExpandsAsAString(): void
    {
        $uri = 'app://self/rows/stringable-ulid';
        $this->resource->get($uri);

        $this->resource->put('app://self/rows/article?ulid=a1');
        $this->assertFalse($this->isStored($uri, false));
    }

    public function testTheDeclarationOnAnOverriddenOnGetIsRead(): void
    {
        $uri = 'app://self/rows/overriding?channelId=c1';
        $this->resource->get($uri);
        $this->assertTrue($this->isStored($uri, false));

        $this->resource->put('app://self/rows/taxonomy?ulid=c1');
        $this->assertFalse($this->isStored($uri, false));
    }

    /** With a UriTagInterface of the application's own, every tag of a donut page takes its format, when the page is stored and when it is refreshed */
    public function testEveryTagOfADonutPageTakesTheBoundUriTagFormatWhenStoredAndRefreshed(): void
    {
        $uriTag = new class implements UriTagInterface {
            public function __invoke(AbstractUri $uri): string
            {
                return 'x-' . (new UriTag(new CacheIdentityFactory(new GlobalServerContext())))($uri);
            }

            /** @param list<array<string, mixed>> $assoc */
            public function fromAssoc(string $uriTemplate, array $assoc): string
            {
                return 'x-' . (new UriTag(new CacheIdentityFactory(new GlobalServerContext())))->fromAssoc($uriTemplate, $assoc);
            }
        };
        $module = ModuleFactory::getInstance('FakeVendor\HelloWorld');
        $module->override(new TwigModule([dirname(__DIR__) . '/tests/Fake/fake-app/var/templates']));
        $module->override(new class ($uriTag) extends AbstractModule {
            public function __construct(private readonly UriTagInterface $uriTag)
            {
                parent::__construct();
            }

            protected function configure(): void
            {
                $this->bind(UriTagInterface::class)->toInstance($this->uriTag);
            }
        });
        $resource = (new Injector($module, __DIR__ . '/tmp'))->getInstance(ResourceInterface::class);
        foreach (['stored', 'refreshed'] as $round) {
            $keys = $this->keys($resource->get('app://self/rows/page-hole'));
            $this->assertContains('x-_rows_taxonomy_ulid=c1', $keys, "the {$round} page");
            $this->assertContains('x-_rows_page-hole_', $keys, "the {$round} page");
            $this->assertContains('x-_rows_plain_channelId=c1', $keys, "the {$round} page");
            $this->assertSame([], array_values(array_filter($keys, static fn (string $key): bool => ! str_starts_with($key, 'x-') && ! str_starts_with($key, 'grp-x-'))), "the {$round} page");
        }
    }

    /** A URI named by two declarations and fromAssoc() is tagged once, and both it and a hand-written key still invalidate */
    public function testAUriDeclaredTwiceIsTaggedOnce(): void
    {
        $uri = 'app://self/rows/doubled?channelId=c1';
        $keys = $this->keys($this->resource->get($uri));
        $this->assertSame(1, array_count_values($keys)[$this->tag('app://self/rows/taxonomy?ulid=c1')] ?? 0);
        $this->assertContains('hand-key', $keys);

        $this->resource->put('app://self/rows/taxonomy?ulid=c1');
        $this->assertFalse($this->isStored($uri, false));

        $this->resource->get($uri);
        $this->storage->invalidateTags(['hand-key']);
        $this->assertFalse($this->isStored($uri, false));
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function notExpandableProvider(): array
    {
        return [
            'variable not an onGet() parameter' => ['app://self/rows/not-parameter?channelId=c1', 'app://self/rows/not-parameter?channelId=c1 onGet()', "'ulid' is not an onGet() parameter"],
            'variable whose only value is an array' => ['app://self/rows/nested-only', 'app://self/rows/nested-only onGet()', "'user' is array"],
            'variable no row holds, nor the top level or the arguments' => ['app://self/rows/row-missing', 'app://self/rows/row-missing onGet()', "no row under 'articles' holds 'ulid'"],
            'variable no row holds, beside an argument of the same name' => ['app://self/rows/renamed-column?id=7', 'app://self/rows/renamed-column?id=7 onGet()', "no row under 'articles' holds 'id'"],
            'variable the rows hold only as an array, beside an argument of the same name' => ['app://self/rows/renamed-column?id=7&shape=nested', 'app://self/rows/renamed-column?id=7&shape=nested onGet()', "'id' is array"],
            'variables no row holds, one of them an argument' => ['app://self/rows/row-missing-pair?channelId=c1', 'app://self/rows/row-missing-pair?channelId=c1 onGet()', "no row under 'articles' holds 'channelId' or 'ulid'"],
            'variable bound by #[ResourceParam]' => ['app://self/rows/resource-param-bound', 'app://self/rows/resource-param-bound onGet()', "'channelId' is bound by #[ResourceParam]"],
            'variable bound by #[ResourceParam] and also in the query' => ['app://self/rows/resource-param-bound?channelId=c1', 'app://self/rows/resource-param-bound?channelId=c1 onGet()', "'channelId' is bound by #[ResourceParam]"],
            'variable bound by a method-level #[ResourceParam]' => ['app://self/rows/method-resource-param-bound', 'app://self/rows/method-resource-param-bound onGet()', "'channelId' is bound by #[ResourceParam]"],
        ];
    }

    #[DataProvider('notExpandableProvider')]
    public function testADeclarationThatCannotExpandThrowsAndStoresNothing(string $uri, string $source, string $reason): void
    {
        try {
            $this->resource->get($uri);
            $this->fail('DependsOnNotExpandable must be thrown');
        } catch (DependsOnNotExpandable $e) {
            $this->assertSame($source, $e->source);
            $this->assertSame($reason, $e->reason);
        }

        $this->assertFalse($this->isStored($uri, false));
    }

    public function testAVariableACookieFillsWithoutADefaultCannotExpand(): void
    {
        $uri = 'app://self/rows/cookie-bound';
        AssistedWebContextParam::setSuperGlobalsOnlyForTestingPurpose(['_COOKIE' => ['channel' => 'c1']]);
        try {
            $this->resource->get($uri);
            $this->fail('DependsOnNotExpandable must be thrown');
        } catch (DependsOnNotExpandable $e) {
            $this->assertSame("no 'channelId'", $e->reason);
        } finally {
            AssistedWebContextParam::setSuperGlobalsOnlyForTestingPurpose([]);
        }

        $this->assertFalse($this->isStored($uri, false));
    }

    /** As BEAR.Resource binds, only the onGet() that runs counts: a #[ResourceParam] on the one it overrides binds nothing */
    public function testAParameterOfAnOverridingOnGetExpandsFromTheQuery(): void
    {
        $uri = 'app://self/rows/resource-param-override?channelId=c1';
        $this->resource->get($uri);
        $this->assertTrue($this->isStored($uri, false));

        $this->resource->put('app://self/rows/taxonomy?ulid=c1');
        $this->assertFalse($this->isStored($uri, false));
    }

    /** @return array<string, array{0: string}> */
    public static function storeProvider(): array
    {
        return [
            'class #[Cacheable]' => ['app://self/rows/ca?channelId=c1'],
            'class #[CacheableResponse]' => ['app://self/rows/cr?channelId=c1'],
            'method #[CacheableResponse]' => ['app://self/rows/mr?channelId=c1'],
            'putStatic() in onGet()' => ['app://self/rows/ps?channelId=c1'],
            '#[Cacheable] page' => ['app://self/rows/page-value'],
            'class #[CacheableResponse] page reading the list' => ['app://self/rows/page-view'],
            'method #[CacheableResponse] page reading the list' => ['app://self/rows/page-donut'],
            'page with the list as a hole' => ['app://self/rows/page-hole'],
            'donut page <- mid <- list' => ['app://self/rows/page-chain-donut'],
        ];
    }

    /** A material is classified before its page renders and rendered again as a request of its own */
    #[DataProvider('storeProvider')]
    public function testEachRowIsExpandedOncePerStore(string $uri): void
    {
        Ulid::$casts = 0;
        $this->resource->get($uri);

        $this->assertSame(2, Ulid::$casts, 'each of the two rows expands its ULID once');
    }

    private function isStored(string $uri, bool $isDonut): bool
    {
        $abstractUri = new Uri($uri);

        return $isDonut ? $this->storage->getDonut($abstractUri) !== null : $this->repository->get($abstractUri) !== null;
    }

    /** @return list<string> */
    private function keys(ResourceObject $ro): array
    {
        return explode(' ', $ro->headers[Header::SURROGATE_KEY] ?? '');
    }

    /** @return list<string> the tags of rows/item URIs, in order */
    private function itemTags(ResourceObject $ro): array
    {
        $item = $this->tag('app://self/rows/item');

        return array_values(array_filter($this->keys($ro), static fn (string $key): bool => str_starts_with($key, $item)));
    }

    private function tag(string $uri): string
    {
        return (new UriTag(new CacheIdentityFactory(new GlobalServerContext())))(new Uri($uri));
    }
}
