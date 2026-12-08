<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** cycle-plain-top -> cycle-plain-mid */
#[Cacheable]
class CyclePlainTop extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/cycle-plain-mid?id={id}')]
    public function onGet(string $id): static
    {
        $this->body = ['id' => $id];

        return $this;
    }
}
