<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** body-cycle-top -> body-x, which is in a cycle with body-y */
#[Cacheable]
class BodyCycleTop extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/body-x?id={id}')]
    public function onGet(string $id): static
    {
        $this->body = ['id' => $id];

        return $this;
    }
}
