<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** generator-y -> generator-x, read from the body */
#[Cacheable]
class GeneratorY extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/generator-x?id={next}')]
    public function onGet(string $id): static
    {
        $this->body = ['next' => $id];

        return $this;
    }
}
