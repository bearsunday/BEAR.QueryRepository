<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** variant-top -> optional-param with its defaulted page */
#[Cacheable]
class VariantTop extends ResourceObject
{
    #[DependsOn(uri: 'app://self/optional-param?id={id}&page=2')]
    public function onGet(string $id): static
    {
        $this->body = ['id' => $id];

        return $this;
    }
}
