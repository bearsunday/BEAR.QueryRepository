<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** concurrent-mid -> c, the id of c set by the test */
#[Cacheable]
class ConcurrentMid extends ResourceObject
{
    public static string $cid = '';

    #[DependsOn(uri: 'app://self/transitive/c?id={cid}')]
    public function onGet(): static
    {
        $this->body = ['cid' => self::$cid];

        return $this;
    }
}
