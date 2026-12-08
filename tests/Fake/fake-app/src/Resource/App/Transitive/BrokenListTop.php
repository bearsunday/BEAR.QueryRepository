<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** broken-list-top -> broken-mid named per request by an exploded query */
#[Cacheable]
class BrokenListTop extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/broken-mid{?id*}')]
    public function onGet(): static
    {
        $this->body = ['id' => [1]];

        return $this;
    }
}
