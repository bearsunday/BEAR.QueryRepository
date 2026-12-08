<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** y -> x -> y, y -> c */
#[Cacheable]
class Y extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/x?id={id}')]
    #[DependsOn(uri: 'app://self/transitive/c?id={id}')]
    public function onGet(string $id): static
    {
        $this->body = ['id' => $id];

        return $this;
    }
}
