<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\Resource\Annotation\Embed;
use BEAR\Resource\ResourceObject;

/** Embeds c twice under one rel and twice as _self */
#[Cacheable]
class Embeds extends ResourceObject
{
    #[Embed(rel: 'c', src: 'app://self/transitive/c?id=first')]
    #[Embed(rel: 'c', src: 'app://self/transitive/c?id=last')]
    #[Embed(rel: '_self', src: 'app://self/transitive/c?id=self-1')]
    #[Embed(rel: '_self', src: 'app://self/transitive/c?id=self-2')]
    public function onGet(): static
    {
        return $this;
    }
}
