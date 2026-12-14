<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** body-mid -> c, the id of c read from the body */
#[Cacheable]
class BodyMid extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/c?id={cid}')]
    public function onGet(string $id): static
    {
        $this->body = ['id' => $id, 'cid' => 'c-' . $id];

        return $this;
    }
}
