<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** app twin -> c */
#[Cacheable]
class Twin extends ResourceObject
{
    #[DependsOn('app://self/transitive/c?id=app')]
    public function onGet(): static
    {
        $this->body = [];

        return $this;
    }
}
