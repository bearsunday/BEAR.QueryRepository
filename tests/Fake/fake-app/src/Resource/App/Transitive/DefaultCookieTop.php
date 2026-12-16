<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** default-cookie-top -> default-cookie-mid, which reads a cookie */
#[Cacheable]
class DefaultCookieTop extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/default-cookie-mid')]
    public function onGet(): static
    {
        $this->body = ['top' => 'default-cookie'];

        return $this;
    }
}
