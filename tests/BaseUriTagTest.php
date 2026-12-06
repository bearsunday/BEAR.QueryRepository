<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\QueryRepository\Internal\BaseUriTag;
use BEAR\QueryRepository\Internal\CacheIdentityFactory;
use BEAR\QueryRepository\Internal\GlobalServerContext;
use BEAR\Resource\ResourceObject;
use BEAR\Resource\Uri;
use ErrorException;
use PHPUnit\Framework\TestCase;
use Ray\Di\Injector;
use Ray\Di\InjectorInterface;

use function restore_error_handler;
use function set_error_handler;

class BaseUriTagTest extends TestCase
{
    private InjectorInterface $injector;

    protected function setUp(): void
    {
        $this->injector = new Injector(ModuleFactory::getInstance('FakeVendor\HelloWorld'), __DIR__ . '/tmp');
    }

    /**
     * A required parameter bound from outside the query (e.g. #[ResourceParam]) is not part of the URI, so not of
     * the group. Reading it from the query would raise a warning, which an app's error handler may turn into an exception.
     */
    public function testARequiredParameterAbsentFromTheQueryIsLeftOutWithoutAWarning(): void
    {
        $ro = new class extends ResourceObject {
            public function onGet(int $id, string $token, int $page = 1): static
            {
                unset($id, $token, $page);

                return $this;
            }
        };
        $ro->uri = new Uri('app://self/item?id=1&page=2');
        $uriTag = new UriTag(new CacheIdentityFactory(new GlobalServerContext()));

        set_error_handler(static function (int $errno, string $errstr): never {
            throw new ErrorException($errstr, 0, $errno);
        });
        try {
            $groupTag = (new BaseUriTag($uriTag, $this->injector->getInstance(CacheIdentityFactory::class)))($ro);
        } finally {
            restore_error_handler();
        }

        $this->assertSame('grp-' . $uriTag(new Uri('app://self/item?id=1')), $groupTag);
    }

    public function testStringableRequiredParameterKeepsItsStringInTheGroupTag(): void
    {
        $ro = new class extends ResourceObject {
            public function onGet(string $id, int $page = 1): static
            {
                unset($id, $page);

                return $this;
            }
        };
        $ro->uri = new Uri('app://self/item');
        $ro->uri->query = ['id' => new FakeStringableId('a'), 'page' => 2];

        $this->assertSame('grp-_item_id=a', (new BaseUriTag(new UriTag(new CacheIdentityFactory(new GlobalServerContext())), $this->injector->getInstance(CacheIdentityFactory::class)))($ro));
    }
}
