<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\Resource\ResourceObject;
use Error;

class BrokenMid extends ResourceObject
{
    public function __construct()
    {
        throw new Error('broken-mid');
    }

    public function onGet(): static
    {
        return $this;
    }
}
