<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** embeds-top -> embeds */
#[Cacheable]
class EmbedsTop extends ResourceObject
{
    #[DependsOn('app://self/transitive/embeds')]
    public function onGet(): static
    {
        $this->body = [];

        return $this;
    }
}
