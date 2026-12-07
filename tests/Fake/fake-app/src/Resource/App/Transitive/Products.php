<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** Each row names one product, which embeds its stock */
#[Cacheable]
class Products extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/product?id={id}', key: 'products')]
    public function onGet(): static
    {
        $this->body = ['products' => [['id' => 'p1'], ['id' => 'p2']]];

        return $this;
    }
}
