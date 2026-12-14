<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** Each code in the list names one b, which depends on its c */
#[Cacheable]
class Codes extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/b?id={codes*}')]
    public function onGet(): static
    {
        $this->body = ['codes' => ['1', '2']];

        return $this;
    }
}
