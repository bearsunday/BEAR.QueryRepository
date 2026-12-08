<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** unavailable-top -> unavailable-mid, which answers 503 */
#[Cacheable]
class UnavailableTop extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/unavailable-mid?id={id}')]
    public function onGet(string $id): static
    {
        $this->body = ['id' => $id];

        return $this;
    }
}
