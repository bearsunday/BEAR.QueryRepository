<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\Resource\Annotation\ResourceParam;
use BEAR\Resource\ResourceObject;

/** Reads dependent-source through its #[ResourceParam] */
#[Cacheable]
class DependentSourceReader extends ResourceObject
{
    public function onGet(string $id, #[ResourceParam(uri: 'app://self/transitive/dependent-source{?id}#leafId', templated: true)] string $leafId): static
    {
        $this->body = ['id' => $id, 'leafId' => $leafId];

        return $this;
    }
}
