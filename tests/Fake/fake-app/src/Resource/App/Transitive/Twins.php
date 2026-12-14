<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** twins -> page://self/transitive/twin and app://self/transitive/twin, which share a tag */
#[Cacheable]
class Twins extends ResourceObject
{
    #[DependsOn('page://self/transitive/twin')]
    #[DependsOn('app://self/transitive/twin')]
    public function onGet(): static
    {
        $this->body = [];

        return $this;
    }
}
