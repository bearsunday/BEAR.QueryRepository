<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** cookie-query-top -> cookie-mid?tok=public, whose tok BEAR.Resource still reads from the cookie */
#[Cacheable]
class CookieQueryTop extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/cookie-mid?tok=public')]
    public function onGet(): static
    {
        $this->body = ['top' => 'cookie-query'];

        return $this;
    }
}
