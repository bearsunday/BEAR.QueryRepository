<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** body-x -> body-y -> body-x, body-x -> c, each read from the body */
#[Cacheable]
class BodyX extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/body-y?id={next}')]
    #[DependsOn(uri: 'app://self/transitive/c?id={cid}')]
    public function onGet(string $id): static
    {
        $this->body = ['id' => $id, 'next' => $id, 'cid' => 'x-' . $id];

        return $this;
    }
}
