<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\Resource\ResourceObject;

/** A resource with no onGet() */
class Getless extends ResourceObject
{
    public function onPut(): static
    {
        return $this;
    }
}
