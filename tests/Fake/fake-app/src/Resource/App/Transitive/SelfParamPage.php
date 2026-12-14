<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\CacheableResponse;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** A donut page: self-param-page -> self-param-mid */
#[CacheableResponse]
class SelfParamPage extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/self-param-mid?id={id}')]
    public function onGet(string $id): static
    {
        $this->body['id'] = $id;

        return $this;
    }
}
