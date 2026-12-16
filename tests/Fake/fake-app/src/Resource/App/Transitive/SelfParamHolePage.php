<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\CacheableResponse;
use BEAR\Resource\Annotation\Embed;
use BEAR\Resource\ResourceObject;

/** A donut page whose hole is self-param-top */
#[CacheableResponse]
class SelfParamHolePage extends ResourceObject
{
    #[Embed(rel: 'hole', src: 'app://self/transitive/self-param-top?id={id}')]
    public function onGet(string $id): static
    {
        $this->body['id'] = $id;

        return $this;
    }
}
