<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\QueryRepository\Exception\CacheStoreException;
use BEAR\QueryRepository\Exception\PurgeNotExpandable;
use BEAR\Resource\ResourceInterface;
use FakeVendor\HelloWorld\Resource\App\ArgumentPurgeWriter;
use FakeVendor\HelloWorld\Resource\App\FanOutWriter;
use FakeVendor\HelloWorld\Resource\App\PagedCategory;
use FakeVendor\HelloWorld\Resource\App\TagPage;
use FakeVendor\HelloWorld\Resource\App\UnboundPurgePage;
use FakeVendor\HelloWorld\Resource\App\UnboundPurgeWriter;
use PHPUnit\Framework\TestCase;
use Ray\Di\AbstractModule;
use Ray\Di\Injector;

/** A #[Purge] written with strings reaches the entries it names */
class DeclaredPurgeTest extends TestCase
{
    private Injector $injector;
    private ResourceInterface $resource;

    protected function setUp(): void
    {
        $this->injector = new Injector(ModuleFactory::getInstance('FakeVendor\HelloWorld'), __DIR__ . '/tmp');
        $this->resource = $this->injector->getInstance(ResourceInterface::class);
        TagPage::$version = 1;
        PagedCategory::$version = 1;
        UnboundPurgeWriter::$writes = 0;
        UnboundPurgePage::$version = 1;

        parent::setUp();
    }

    public function testEntryFetchedWithAStringableIsPurgedByItsString(): void
    {
        $this->resource->get('app://self/tag-page', ['id' => new FakeStringableId('a')]);
        $this->resource->get('app://self/tag-page', ['id' => 'b']);

        $this->resource->post('app://self/fan-out-writer', ['id' => 'a']);

        $this->assertSame(['v' => 'a:1:v2'], $this->resource->get('app://self/tag-page', ['id' => new FakeStringableId('a')])->body);
        $this->assertSame(['v' => 'b:1:v1'], $this->resource->get('app://self/tag-page', ['id' => 'b'])->body);
    }

    public function testStringablesOfDifferentValuesKeepTheirOwnEntries(): void
    {
        $this->resource->get('app://self/tag-page', ['id' => new FakeStringableId('a')]);

        $this->assertSame(['v' => 'b:1:v1'], $this->resource->get('app://self/tag-page', ['id' => new FakeStringableId('b')])->body);
    }

    public function testWriteCalledWithoutAUriPurgesFromItsBody(): void
    {
        $this->resource->get('app://self/tag-page', ['id' => 'a']);
        $this->resource->get('app://self/tag-page', ['id' => 'b']);
        $writer = $this->injector->getInstance(FanOutWriter::class);

        $writer->onPost('a');

        $this->assertSame(['v' => 'a:1:v2'], $this->resource->get('app://self/tag-page', ['id' => 'a'])->body);
        $this->assertSame(['v' => 'b:1:v1'], $this->resource->get('app://self/tag-page', ['id' => 'b'])->body);
    }

    public function testWriteCalledWithoutAUriPurgesFromItsArguments(): void
    {
        $this->resource->get('app://self/tag-page', ['id' => 'a']);
        $this->resource->get('app://self/tag-page', ['id' => 'b']);

        $this->injector->getInstance(ArgumentPurgeWriter::class)->onPost('a');

        $this->assertSame(['v' => 'a:1:v2'], $this->resource->get('app://self/tag-page', ['id' => 'a'])->body);
        $this->assertSame(['v' => 'b:1:v1'], $this->resource->get('app://self/tag-page', ['id' => 'b'])->body);
    }

    public function testOmittedDefaultArgumentIsLeftOutAsARequestLeavesItOut(): void
    {
        $this->resource->get('app://self/tag-page', ['id' => 'a', 'page' => 2]);
        $this->resource->get('app://self/tag-page', ['id' => 'b']);

        $this->injector->getInstance(ArgumentPurgeWriter::class)->onPut('a');

        $this->assertSame(['v' => 'a:2:v2'], $this->resource->get('app://self/tag-page', ['id' => 'a', 'page' => 2])->body);
        $this->assertSame(['v' => 'b:1:v1'], $this->resource->get('app://self/tag-page', ['id' => 'b'])->body);
    }

    public function testArgumentReachesASnakeCaseTemplateVariable(): void
    {
        $this->resource->get('app://self/paged-category', ['category_id' => 1, 'page' => 1]);
        $this->resource->get('app://self/paged-category', ['category_id' => 1, 'page' => 2]);

        $this->injector->getInstance(ArgumentPurgeWriter::class)->onPatch(1, 2);

        $this->assertSame(['v' => '1:1:20:v1'], $this->resource->get('app://self/paged-category', ['category_id' => 1, 'page' => 1])->body);
        $this->assertSame(['v' => '1:2:20:v2'], $this->resource->get('app://self/paged-category', ['category_id' => 1, 'page' => 2])->body);
    }

    public function testInputArgumentReachesASnakeCaseTemplateVariable(): void
    {
        $this->resource->get('app://self/paged-category', ['category_id' => 1, 'page' => 1]);
        $this->resource->get('app://self/paged-category', ['category_id' => 1, 'page' => 2]);

        $this->injector->getInstance(ArgumentPurgeWriter::class)->onDelete(1, 2);

        $this->assertSame(['v' => '1:1:20:v1'], $this->resource->get('app://self/paged-category', ['category_id' => 1, 'page' => 1])->body);
        $this->assertSame(['v' => '1:2:20:v2'], $this->resource->get('app://self/paged-category', ['category_id' => 1, 'page' => 2])->body);
    }

    public function testVariableWithoutAValueThrowsAfterTheWrite(): void
    {
        try {
            $this->resource->post('app://self/unbound-purge-writer', ['id' => 'a']);
            $this->fail('PurgeNotExpandable expected');
        } catch (PurgeNotExpandable $e) {
            $this->assertSame(UnboundPurgeWriter::class . '::onPost', $e->method);
            $this->assertSame("#[Purge(uri: 'app://self/tag-page?id={tag}')]", $e->declaration);
            $this->assertSame(['tag'], $e->missing);
        }

        $this->assertSame(1, UnboundPurgeWriter::$writes);
    }

    public function testWrittenResourceAndExpandableDeclarationsArePurgedBeforeTheThrow(): void
    {
        $this->resource->get('app://self/unbound-purge-page', ['id' => 'x']);
        $this->resource->get('app://self/tag-page', ['id' => 'x']);

        try {
            $this->resource->put('app://self/unbound-purge-page', ['id' => 'x']);
            $this->fail('PurgeNotExpandable expected');
        } catch (PurgeNotExpandable $e) {
            $this->assertSame("#[Purge(uri: 'app://self/tag-page?id={tag}')]", $e->declaration);
        }

        $this->assertSame(['v' => 'x:v2'], $this->resource->get('app://self/unbound-purge-page', ['id' => 'x'])->body);
        $this->assertSame(['v' => 'x:1:v2'], $this->resource->get('app://self/tag-page', ['id' => 'x'])->body);
    }

    public function testCacheStoreFailureOfTheSameWriteIsThrownFirst(): void
    {
        $module = ModuleFactory::getInstance('FakeVendor\HelloWorld');
        $module->override(new class extends AbstractModule {
            protected function configure(): void
            {
                $this->bind(PurgerInterface::class)->to(FakeThrowingPurger::class);
            }
        });
        $resource = (new Injector($module, __DIR__ . '/tmp'))->getInstance(ResourceInterface::class);

        $this->expectException(CacheStoreException::class);
        $resource->put('app://self/unbound-purge-page', ['id' => 'x']);
    }

    public function testNullVariableThrowsForARefresh(): void
    {
        try {
            $this->resource->put('app://self/unbound-purge-writer', ['tag' => null]);
            $this->fail('PurgeNotExpandable expected');
        } catch (PurgeNotExpandable $e) {
            $this->assertSame("#[Refresh(uri: 'app://self/tag-page?id={tag}')]", $e->declaration);
            $this->assertSame(['tag'], $e->missing);
        }
    }

    public function testVariableSetInTheBodyIsExpanded(): void
    {
        $this->resource->get('app://self/tag-page', ['id' => 'a']);

        $this->resource->patch('app://self/unbound-purge-writer', ['id' => 'a']);

        $this->assertSame(['v' => 'a:1:v2'], $this->resource->get('app://self/tag-page', ['id' => 'a'])->body);
    }
}
