<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\Resource\Annotation\ResourceParam;
use BEAR\Resource\ResourceObject;

/** Reads param-source through its #[ResourceParam] and names nothing from it; not cached */
class ParamPlainMid extends ResourceObject
{
    public function onGet(string $id, #[ResourceParam(uri: 'app://self/transitive/param-source{?id}#leafId', templated: true)] string $leafId): static
    {
        $this->body = ['id' => $id, 'leafId' => $leafId];

        return $this;
    }
}
