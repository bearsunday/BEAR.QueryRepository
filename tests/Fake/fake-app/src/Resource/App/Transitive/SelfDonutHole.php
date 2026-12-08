<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** self-donut-hole -> self-donut-dep */
#[Cacheable]
class SelfDonutHole extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/self-donut-dep?id={id}')]
    public function onGet(string $id): static
    {
        $this->body = ['id' => $id];

        return $this;
    }
}
