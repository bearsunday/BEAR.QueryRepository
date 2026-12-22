<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceInterface;
use BEAR\Resource\ResourceObject;

/** Names c from its body, so a resource that depends on it runs it; its run takes several round trips to the pool */
#[Cacheable]
class ConcurrentSlowMid extends ResourceObject
{
    public function __construct(
        private readonly ResourceInterface $resource,
    ) {
    }

    #[DependsOn(uri: 'app://self/transitive/c?id={cid}')]
    public function onGet(): static
    {
        foreach (['slow-1', 'slow-2', 'slow-3'] as $id) {
            $this->resource->get('app://self/transitive/c', ['id' => $id]);
        }

        $this->body = ['cid' => 'slow'];

        return $this;
    }
}
