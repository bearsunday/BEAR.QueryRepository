<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** missing-top -> missing-mid, which embeds a URI with no resource behind it */
#[Cacheable]
class MissingTop extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/missing-mid')]
    public function onGet(): static
    {
        $this->body = ['top' => 'missing'];

        return $this;
    }
}
