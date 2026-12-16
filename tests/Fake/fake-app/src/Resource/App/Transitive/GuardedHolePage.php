<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\CacheableResponse;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\Annotation\Embed;
use BEAR\Resource\ResourceObject;

/** A donut page that cannot read guarded-mid, and neither can its hole self-param-top */
#[CacheableResponse]
class GuardedHolePage extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/guarded-mid')]
    #[Embed(rel: 'hole', src: 'app://self/transitive/self-param-top?id={id}')]
    public function onGet(string $id): static
    {
        $this->body['id'] = $id;

        return $this;
    }
}
