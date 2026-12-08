<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** object-body-child -> object-body-parent, which embeds object-body-child */
#[Cacheable]
class ObjectBodyChild extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/object-body-parent?id={id}')]
    public function onGet(string $id): static
    {
        $this->body = ['id' => $id];

        return $this;
    }
}
