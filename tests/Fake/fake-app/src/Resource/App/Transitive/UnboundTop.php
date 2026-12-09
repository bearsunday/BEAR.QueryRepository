<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** unbound-top -> unbound-mid, whose binding is missing */
#[Cacheable]
class UnboundTop extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/unbound-mid')]
    public function onGet(): static
    {
        $this->body = ['top' => 'unbound'];

        return $this;
    }
}
