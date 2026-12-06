<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\QueryRepository\Internal\CacheIdentityFactory;
use BEAR\QueryRepository\Internal\GlobalServerContext;
use BEAR\Resource\Uri;
use PHPUnit\Framework\TestCase;

class UtiTagTest extends TestCase
{
    public function testInvoke(): void
    {
        $key = (new UriTag(new CacheIdentityFactory(new GlobalServerContext())))(new Uri('app://self/foo?a=1&b=2'));
        $this->assertSame('_foo_a=1_b=2', (string) $key);
        $key2 = (new UriTag(new CacheIdentityFactory(new GlobalServerContext())))(new Uri('app://self/foo?b=2&a=1'));
        $this->assertSame('_foo_a=1_b=2', (string) $key2);
    }

    public function testFromAssoc(): void
    {
        $list = (new UriTag(new CacheIdentityFactory(new GlobalServerContext())))->fromAssoc(
            'app://self/item{?id}',
            [
                ['id' => '1', 'name' => 'a'],
                ['id' => '2', 'name' => 'b'],
            ],
        );
        $this->assertSame('_item_id=1 _item_id=2', $list);
    }
}
