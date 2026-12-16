<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** Read through a #[ResourceParam]; not cached, and depends on param-leaf */
class DependentSource extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/param-leaf?id=leaf-{id}')]
    public function onGet(string $id): static
    {
        $this->body = ['leafId' => 'leaf-' . $id];

        return $this;
    }
}
