<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** donut-parent-top -> donut-parent, which embeds donut-child */
#[Cacheable]
class DonutParentTop extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/donut-parent?id={id}')]
    public function onGet(string $id): static
    {
        $this->body = ['id' => $id];

        return $this;
    }
}
