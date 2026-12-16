<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** stored-cookie-top -> stored-cookie-mid, which reads a cookie and is cached */
#[Cacheable]
class StoredCookieTop extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/stored-cookie-mid')]
    public function onGet(): static
    {
        $this->body = ['top' => 'stored-cookie'];

        return $this;
    }
}
