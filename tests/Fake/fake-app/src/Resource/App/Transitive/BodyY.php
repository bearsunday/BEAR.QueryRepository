<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** body-y -> body-x -> body-y, body-y -> c, each read from the body */
#[Cacheable]
class BodyY extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/body-x?id={next}')]
    #[DependsOn(uri: 'app://self/transitive/c?id={cid}')]
    public function onGet(string $id): static
    {
        $this->body = ['id' => $id, 'next' => $id, 'cid' => 'cycle-' . $id];

        return $this;
    }
}
