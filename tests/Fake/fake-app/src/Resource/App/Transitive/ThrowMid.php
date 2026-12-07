<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;
use RuntimeException;

/** throw-mid -> c, read from a body it never returns */
class ThrowMid extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/c?id={cid}')]
    public function onGet(string $id): static
    {
        throw new RuntimeException('throw-mid ' . $id);
    }
}
