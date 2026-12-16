<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** broken-top -> broken-mid, whose constructor throws an Error */
#[Cacheable]
class BrokenTop extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/broken-mid')]
    public function onGet(): static
    {
        $this->body = ['top' => 'broken'];

        return $this;
    }
}
