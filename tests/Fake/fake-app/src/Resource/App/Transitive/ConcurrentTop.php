<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** concurrent-top -> concurrent-mid -> c */
#[Cacheable]
class ConcurrentTop extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/concurrent-mid')]
    public function onGet(): static
    {
        $this->body = [];

        return $this;
    }
}
