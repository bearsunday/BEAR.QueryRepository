<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\Annotation\Embed;
use BEAR\Resource\ResourceObject;

/** Embeds query-order-child, which depends on query-order-parent; query-order-parent -> c, read from the body */
#[Cacheable]
class QueryOrderParent extends ResourceObject
{
    public static int $runs = 0;

    #[Embed(rel: 'child', src: 'app://self/transitive/query-order-child?a={a}&b={b}')]
    #[DependsOn(uri: 'app://self/transitive/c?id={cid}')]
    public function onGet(string $a, string $b): static
    {
        self::$runs++;
        $this->body['a'] = $a;
        $this->body['b'] = $b;
        $this->body['cid'] = 'query-order-' . $a;

        return $this;
    }
}
