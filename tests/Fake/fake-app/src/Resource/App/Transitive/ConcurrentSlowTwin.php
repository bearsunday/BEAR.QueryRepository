<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceInterface;
use BEAR\Resource\ResourceObject;

/** Reads c first, so it reaches concurrent-slow-mid while ConcurrentSlowTop, started with it, runs that */
#[Cacheable]
class ConcurrentSlowTwin extends ResourceObject
{
    public function __construct(
        private readonly ResourceInterface $resource,
    ) {
    }

    #[DependsOn(uri: 'app://self/transitive/concurrent-slow-mid')]
    public function onGet(): static
    {
        $this->resource->get('app://self/transitive/c', ['id' => 'twin']);
        $this->body = [];

        return $this;
    }
}
