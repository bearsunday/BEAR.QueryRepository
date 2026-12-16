<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** catalog -> products, and catalog -> each product it lists */
#[Cacheable]
class Catalog extends ResourceObject
{
    #[DependsOn('app://self/transitive/products')]
    #[DependsOn(uri: 'app://self/transitive/product?id={id}', key: 'products')]
    public function onGet(): static
    {
        $this->body = ['products' => [['id' => 'p1']]];

        return $this;
    }
}
