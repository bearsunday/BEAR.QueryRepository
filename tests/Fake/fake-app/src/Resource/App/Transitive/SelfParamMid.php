<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\Resource\Annotation\Embed;
use BEAR\Resource\Annotation\ResourceParam;
use BEAR\Resource\ResourceObject;

/** Its _self embed takes the id from a #[ResourceParam]; not cached */
class SelfParamMid extends ResourceObject
{
    #[Embed(rel: '_self', src: 'app://self/transitive/param-leaf?id={leafId}')]
    public function onGet(string $id, #[ResourceParam(uri: 'app://self/transitive/param-source{?id}#leafId', templated: true)] string $leafId): static
    {
        $this->body['id'] = $id;

        return $this;
    }
}
