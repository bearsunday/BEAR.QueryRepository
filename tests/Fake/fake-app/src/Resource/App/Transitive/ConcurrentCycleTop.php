<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** concurrent-cycle-top -> concurrent-cycle-mid, whose coroutine reads concurrent-cycle-child -> concurrent-cycle-mid */
#[Cacheable]
class ConcurrentCycleTop extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/concurrent-cycle-mid')]
    public function onGet(): static
    {
        $this->body = [];

        return $this;
    }
}
