<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** Two paths to c: top -> left -> c and top -> right -> b -> c */
#[Cacheable]
class Top extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/left?id={id}')]
    #[DependsOn(uri: 'app://self/transitive/right?id={id}')]
    public function onGet(string $id): static
    {
        $this->body = ['id' => $id];

        return $this;
    }
}
