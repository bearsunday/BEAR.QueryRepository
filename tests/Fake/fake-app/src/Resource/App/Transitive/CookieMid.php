<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;
use Ray\WebContextParam\Annotation\CookieParam;

/** cookie-mid names c from a cookie, which its URI does not hold; not cached */
class CookieMid extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/c?id={cid}')]
    public function onGet(#[CookieParam('tok')] string $tok): static
    {
        $this->body = ['cid' => 'cookie-' . $tok];

        return $this;
    }
}
