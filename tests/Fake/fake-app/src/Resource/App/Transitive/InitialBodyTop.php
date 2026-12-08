<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** initial-body-top -> initial-body-mid -> c */
#[Cacheable]
class InitialBodyTop extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/initial-body-mid?id={id}')]
    public function onGet(string $id): static
    {
        $this->body = ['id' => $id];

        return $this;
    }
}
