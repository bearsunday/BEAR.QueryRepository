<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\Resource\Annotation\Embed;
use BEAR\Resource\Annotation\ResourceParam;
use BEAR\Resource\ResourceObject;

/** Embeds param-leaf, whose id its #[ResourceParam] reads from param-source; not cached */
class ParamMid extends ResourceObject
{
    #[Embed(rel: 'leaf', src: 'app://self/transitive/param-leaf?id={leafId}')]
    public function onGet(string $id, #[ResourceParam(uri: 'app://self/transitive/param-source{?id}#leafId', templated: true)] string $leafId): static
    {
        $this->body['id'] = $id;

        return $this;
    }
}
