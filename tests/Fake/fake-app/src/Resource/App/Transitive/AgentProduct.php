<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** agent-product -> product, which embeds stock */
#[Cacheable]
class AgentProduct extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/product?id={id}')]
    public function onGet(string $id): static
    {
        $this->body = ['id' => $id];

        return $this;
    }
}
