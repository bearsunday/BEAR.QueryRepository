<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceInterface;
use BEAR\Resource\ResourceObject;

/** Not cached; its dependency key comes from its body, so it is run to be read */
class RunMid extends ResourceObject
{
    public function __construct(
        private readonly ResourceInterface $resource,
    ) {
    }

    #[DependsOn(uri: 'app://self/transitive/c?id={cid}')]
    public function onGet(string $id): static
    {
        $this->resource->get('app://self/transitive/run-inner', ['id' => $id]);
        $this->body = ['id' => $id, 'cid' => 'run-' . $id];

        return $this;
    }
}
