<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** cookie-top -> cookie-mid, which reads a cookie */
#[Cacheable]
class CookieTop extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/cookie-mid')]
    public function onGet(string $id): static
    {
        $this->body = ['id' => $id];

        return $this;
    }
}
