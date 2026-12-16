<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** lacking-path-top -> paged named by a reserved expansion, without the page paged requires */
#[Cacheable]
class LackingPathTop extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/{+path}')]
    public function onGet(): static
    {
        $this->body = ['path' => 'paged'];

        return $this;
    }
}
