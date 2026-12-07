<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\QueryRepository\Internal\CacheIdentityFactory;
use BEAR\QueryRepository\Internal\GlobalServerContext;
use BEAR\Resource\ResourceInterface;
use BEAR\Resource\Uri;
use FakeVendor\HelloWorld\Resource\App\Transitive\BodyParent;
use FakeVendor\HelloWorld\Resource\App\Transitive\C;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ray\Di\Injector;

use function explode;

/** A resource that #[DependsOn] a URI also depends on what that URI depends on */
class TransitiveDependsOnTest extends TestCase
{
    private ResourceInterface $resource;
    private QueryRepositoryInterface $repository;

    protected function setUp(): void
    {
        $injector = new Injector(ModuleFactory::getInstance('FakeVendor\HelloWorld'), __DIR__ . '/tmp');
        $this->repository = $injector->getInstance(QueryRepositoryInterface::class);
        $this->resource = $injector->getInstance(ResourceInterface::class);
        C::$runs = 0;
        BodyParent::$runs = 0;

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
        ];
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

    public function testTheEntryCarriesTheTagsOfEachDependency(): void
    {
        $this->resource->get('app://self/transitive/c?id=1');
        $this->resource->get('app://self/transitive/b?id=1');
        $a = $this->resource->get('app://self/transitive/a?id=1');

        $keys = explode(' ', $a->headers[Header::SURROGATE_KEY] ?? '');
        $this->assertContains($this->tag('app://self/transitive/b?id=1'), $keys);
        $this->assertContains($this->tag('app://self/transitive/c?id=1'), $keys);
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
