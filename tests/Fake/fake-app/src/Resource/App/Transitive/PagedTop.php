<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** paged-top -> paged, without the page paged requires */
#[Cacheable]
class PagedTop extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/paged')]
    public function onGet(): static
    {
        $this->body = [];

        return $this;
    }
}
