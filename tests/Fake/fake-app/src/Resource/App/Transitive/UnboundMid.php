<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\Resource\ResourceObject;

/** unbound-mid takes an interface the module does not bind */
class UnboundMid extends ResourceObject
{
    public function __construct(public UnboundInterface $service)
    {
    }

    public function onGet(): static
    {
        return $this;
    }
}
