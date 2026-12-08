<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\Page\Transitive;

use BEAR\RepositoryModule\Annotation\CacheableResponse;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** page keyed -> c, stored with the keys a CDN reads */
#[CacheableResponse]
class Keyed extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/c?id=keyed-{id}')]
    public function onGet(string $id): static
    {
        $this->body = ['id' => $id];

        return $this;
    }
}
