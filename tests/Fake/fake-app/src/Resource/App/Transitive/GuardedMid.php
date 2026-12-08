<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\Resource\ResourceObject;
use RuntimeException;

/** guarded-mid is built only in a request with a signed-in user; not cached */
class GuardedMid extends ResourceObject
{
    public function __construct()
    {
        throw new RuntimeException('no signed-in user');
    }

    public function onGet(): static
    {
        return $this;
    }
}
