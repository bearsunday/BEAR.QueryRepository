<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** Each row names one b, which depends on its c */
#[Cacheable]
class Rows extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/b?id={id}', key: 'rows')]
    public function onGet(): static
    {
        $this->body = ['rows' => [['id' => '1'], ['id' => '2']]];

        return $this;
    }
}
