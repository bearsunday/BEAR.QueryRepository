<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\RepositoryModule\Annotation\DonutCache;
use BEAR\Resource\ResourceObject;

/** donut-mid -> c, read from the body; once its donut is stored, it answers without a body */
#[DonutCache]
class DonutMid extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/c?id={cid}')]
    public function onGet(string $id): static
    {
        $this->body = ['id' => $id, 'cid' => 'donut-' . $id];

        return $this;
    }
}
