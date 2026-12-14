<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** query-order-child -> query-order-parent, which embeds query-order-child */
#[Cacheable]
class QueryOrderChild extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/query-order-parent?a={a}&b={b}')]
    public function onGet(string $a, string $b): static
    {
        $this->body = ['a' => $a, 'b' => $b];

        return $this;
    }
}
