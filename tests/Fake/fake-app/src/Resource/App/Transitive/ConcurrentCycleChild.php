<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

#[Cacheable]
class ConcurrentCycleChild extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/concurrent-cycle-mid')]
    public function onGet(): static
    {
        $this->body = [];

        return $this;
    }
}
