<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\DonutCache;
use BEAR\Resource\Annotation\Embed;
use BEAR\Resource\Annotation\ResourceParam;
use BEAR\Resource\ResourceObject;

/** Embeds param-leaf, whose id its #[ResourceParam] reads from param-source; stored as a donut */
#[DonutCache]
class DonutParamMid extends ResourceObject
{
    #[Embed(rel: 'leaf', src: 'app://self/transitive/param-leaf?id={leafId}')]
    public function onGet(string $id, #[ResourceParam(uri: 'app://self/transitive/param-source{?id}#leafId', templated: true)] string $leafId): static
    {
        $this->body['id'] = $id;

        return $this;
    }
}
