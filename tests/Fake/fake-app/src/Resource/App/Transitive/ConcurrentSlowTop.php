<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

#[Cacheable]
class ConcurrentSlowTop extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/concurrent-slow-mid')]
    public function onGet(): static
    {
        $this->body = [];

        return $this;
    }
}
