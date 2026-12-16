<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\Annotation\ResourceParam;
use BEAR\Resource\ResourceObject;

/** Names c from its body and reads cycle-source, which depends on it, through its #[ResourceParam] */
#[Cacheable]
class CycleMid extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/c?id={cid}')]
    public function onGet(string $id, #[ResourceParam(uri: 'app://self/transitive/cycle-source{?id}#value', templated: true)] string $value): static
    {
        $this->body = ['id' => $id, 'cid' => 'mid-' . $id, 'value' => $value];

        return $this;
    }
}
