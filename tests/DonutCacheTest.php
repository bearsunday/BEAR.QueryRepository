<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\QueryRepository\Internal\CacheDependencyCollector;
use BEAR\QueryRepository\Internal\CacheIdentityFactory;
use BEAR\QueryRepository\Internal\Dependencies;
use BEAR\QueryRepository\Internal\DonutTemplate;
use BEAR\QueryRepository\Internal\GlobalServerContext;
use BEAR\QueryRepository\Internal\TagSet;
use BEAR\Resource\AbstractUri;
use BEAR\Resource\ResourceInterface;
use BEAR\Resource\ResourceObject;
use Madapaja\TwigModule\TwigModule;
use PHPUnit\Framework\TestCase;
use Ray\Di\Injector;
use Ray\Di\InjectorInterface;

use function dirname;
use function gmdate;
use function time;

class DonutCacheTest extends TestCase
{
    private ResourceInterface $resource;
    private InjectorInterface $injector;

    protected function setUp(): void
    {
        $namespace = 'FakeVendor\HelloWorld';
        $module = ModuleFactory::getInstance($namespace);
        $path = dirname(__DIR__) . '/tests/Fake/fake-app/var/templates';
        $module->override(new TwigModule([$path]));
        $injector = new Injector($module, __DIR__ . '/tmp');
        $this->injector = $injector;
        $this->resource = $injector->getInstance(ResourceInterface::class);

        parent::setUp();
    }

    public function testGetState(): void
    {
        $headers = ['Content-Type' => 'application/xml;'];
        $donut = new ResourceDonut(new DonutTemplate('cmt=' . ResourceDonut::placeholder('page://self/html/comment'), $headers, 200), null, true);
        $blog = $this->resource->get('page://self/html/blog-posting');
        $ro = $donut->refresh($this->resource, $blog, $this->dependencies($blog->uri));
        $this->assertInstanceOf(ResourceObject::class, $ro);
        $this->assertSame('cmt=comment01', $ro->view);
        $this->assertSame($headers['Content-Type'], $ro->headers['Content-Type']);
    }

    public function testHolesOfATemplate(): void
    {
        $template = 'a=' . ResourceDonut::placeholder('page://self/html/comment?id=1&name=a b') . ' b=' . ResourceDonut::placeholder('app://self/c');
        $donut = new ResourceDonut(new DonutTemplate($template, [], 200), null, true);

        $this->assertSame(['page://self/html/comment?id=1&name=a b', 'app://self/c'], $donut->holes());
    }

    public function testGetUnchangedLastModified(): void
    {
        $ro = $this->resource->get('page://self/html/comment');
        $view = $ro->toString();
        $ro->headers[Header::LAST_MODIFIED] = gmdate(Header::RFC7231, 1000);
        $donut = (new ResourceDonut(new DonutTemplate('tmpl', [], 200), null, true))->withContentState($ro);

        // identical content carries over the recorded Last-Modified
        $this->assertSame(1000, $donut->getUnchangedLastModified($view));
        // changed content advances Last-Modified (null lets the caller use the current time)
        $this->assertNull($donut->getUnchangedLastModified('changed content'));
        // a donut without recorded content state (e.g. putDonut) never carries over
        $this->assertNull((new ResourceDonut(new DonutTemplate('tmpl', [], 200), null, false))->getUnchangedLastModified($view));
    }

    public function testContentStateUpdateKeepsLastModifiedMovingForward(): void
    {
        $ro = $this->resource->get('page://self/html/comment');
        $view = $ro->toString();
        $ro->headers[Header::LAST_MODIFIED] = gmdate(Header::RFC7231, 1000);
        $donut = (new ResourceDonut(new DonutTemplate('tmpl', [], 200), null, true))->withContentState($ro);

        // A→B: the state recorded at refresh becomes the new comparison base
        $this->assertNull($donut->getUnchangedLastModified('changed content'));
        $ro->headers[Header::LAST_MODIFIED] = gmdate(Header::RFC7231, 2000);
        $ro->view = 'changed content';
        $donut = $donut->withContentState($ro);

        // B→B: stable at the change time
        $this->assertSame(2000, $donut->getUnchangedLastModified('changed content'));
        // B→A: must not revive the older Last-Modified recorded for A
        $this->assertNull($donut->getUnchangedLastModified($view));
    }

    public function testZeroTtlRecordsNoTemplateExpiry(): void
    {
        // 0 does not mean "already lapsed": the storage only calls expiresAfter()
        // for a positive value, so the entry is stored with no expiry and there is no
        // lifetime to carry. Recording time() here would report 0 remaining on the next
        // refresh and stop the content-state write of an entry that never expires.
        $donut = (new ResourceDonut(new DonutTemplate('tmpl', [], 200), null, true))->withStorageState(0, ['tag']);

        $this->assertNull($donut->getRemainingStorageTtl());
        $this->assertSame(['tag'], $donut->getStorageTags());
    }

    public function testStorageStatePreservesExplicitTtlAndTags(): void
    {
        $donut = (new ResourceDonut(new DonutTemplate('tmpl', [], 200), null, true))->withStorageState(100, ['original-tag']);
        $remainingTtl = $donut->getRemainingStorageTtl();

        $this->assertNotNull($remainingTtl);
        $this->assertGreaterThanOrEqual(99, $remainingTtl);
        $this->assertLessThanOrEqual(100, $remainingTtl);
        $this->assertSame(['original-tag'], $donut->getStorageTags());
    }

    public function testExpiringTemplateReportsNoRemainingStorageTtl(): void
    {
        // A template entry whose recorded lifetime has just lapsed: the state must not be
        // re-saved with a fresh one, so the remaining time reads 0 rather than negative.
        $donut = new ResourceDonut(new DonutTemplate('tmpl', [], 200), null, true, 1000, 'hash', time() - 5, ['original-tag']);

        $this->assertSame(0, $donut->getRemainingStorageTtl());
    }

    public function testDonutReplaysTheStatusCodeItWasStoredWith(): void
    {
        // The refresh path has no page state to read the code from, so the donut carries it.
        $donut = new ResourceDonut(new DonutTemplate('tmpl', [], 301), null, true);
        $ro = $this->resource->get('page://self/html/comment');

        $donut->refresh($this->resource, $ro, $this->dependencies($ro->uri));

        $this->assertSame(301, $ro->code);
    }

    private function dependencies(AbstractUri $uri): Dependencies
    {
        return $this->injector->getInstance(CacheDependencyCollector::class)->begin(new TagSet([(new UriTag(new CacheIdentityFactory(new GlobalServerContext())))($uri)]));
    }
}
