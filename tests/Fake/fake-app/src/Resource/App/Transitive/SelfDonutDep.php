<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\CacheableResponse;
use BEAR\Resource\Annotation\Embed;
use BEAR\Resource\Annotation\ResourceParam;
use BEAR\Resource\ResourceObject;

/** A donut page: its _self embed takes the id from a #[ResourceParam], and c is its hole */
#[CacheableResponse]
class SelfDonutDep extends ResourceObject
{
    #[Embed(rel: '_self', src: 'app://self/transitive/param-leaf?id={leafId}')]
    #[Embed(rel: 'c', src: 'app://self/transitive/c?id=self-{id}')]
    public function onGet(string $id, #[ResourceParam(uri: 'app://self/transitive/param-source{?id}#leafId', templated: true)] string $leafId): static
    {
        $this->body['id'] = $id;

        return $this;
    }
}
