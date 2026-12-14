<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** dependent-source-top -> dependent-source-plain-reader */
#[Cacheable]
class DependentSourceTop extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/dependent-source-plain-reader?id={id}')]
    public function onGet(string $id): static
    {
        $this->body = ['id' => $id];

        return $this;
    }
}
