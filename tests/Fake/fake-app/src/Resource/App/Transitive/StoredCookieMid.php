<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;
use Ray\WebContextParam\Annotation\CookieParam;

/** stored-cookie-mid names c from a cookie, or from the default without one; cached */
#[Cacheable]
class StoredCookieMid extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/c?id={tok}')]
    public function onGet(#[CookieParam('tok')] string $tok = 'guest'): static
    {
        $this->body = ['tok' => $tok];

        return $this;
    }
}
