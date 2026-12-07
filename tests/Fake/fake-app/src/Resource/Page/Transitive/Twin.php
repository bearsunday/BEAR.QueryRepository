<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\Page\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** page twin -> c */
#[Cacheable]
class Twin extends ResourceObject
{
    #[DependsOn('app://self/transitive/c?id=page')]
    public function onGet(): static
    {
        $this->body = [];

        return $this;
    }
}
