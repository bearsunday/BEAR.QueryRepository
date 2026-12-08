<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** lacking-list-top -> paged named per request by an exploded query without the page paged requires */
#[Cacheable]
class LackingListTop extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/paged{?q*}')]
    public function onGet(): static
    {
        $this->body = ['q' => [5]];

        return $this;
    }
}
