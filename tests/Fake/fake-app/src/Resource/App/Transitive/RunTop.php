<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** run-top -> run-mid, which reads run-inner, which depends on run-mid */
#[Cacheable]
class RunTop extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/run-mid?id={id}')]
    public function onGet(string $id): static
    {
        $this->body = ['id' => $id];

        return $this;
    }
}
