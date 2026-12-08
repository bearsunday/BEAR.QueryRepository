<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** Depends on cycle-mid, which reads it */
#[Cacheable]
class CycleSource extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/cycle-mid?id={id}')]
    #[DependsOn(uri: 'app://self/transitive/c?id=q-{id}')]
    public function onGet(string $id): static
    {
        $this->body = ['value' => 'v' . $id];

        return $this;
    }
}
