<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\Resource\ResourceObject;

/** What each #[ResourceParam] of the param fixtures reads */
class ParamSource extends ResourceObject
{
    public function onGet(string $id): static
    {
        $this->body = ['leafId' => 'leaf-' . $id];

        return $this;
    }
}
