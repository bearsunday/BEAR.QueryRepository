<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\CacheableResponse;
use BEAR\Resource\Annotation\Embed;
use BEAR\Resource\ResourceObject;

/** A donut page whose hole is self-donut-hole */
#[CacheableResponse]
class SelfDonutPage extends ResourceObject
{
    #[Embed(rel: 'hole', src: 'app://self/transitive/self-donut-hole?id={id}')]
    public function onGet(string $id): static
    {
        $this->body['id'] = $id;

        return $this;
    }
}
