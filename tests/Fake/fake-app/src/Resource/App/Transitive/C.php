<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\Resource\ResourceObject;

/** The end of each chain: depends on nothing */
#[Cacheable]
class C extends ResourceObject
{
    public static int $runs = 0;

    public function onGet(string $id): static
    {
        self::$runs++;
        $this->body = ['id' => $id];

        return $this;
    }
}
