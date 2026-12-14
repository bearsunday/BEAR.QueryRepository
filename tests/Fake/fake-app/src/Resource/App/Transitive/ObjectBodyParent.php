<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use ArrayObject;
use BEAR\QueryRepository\FakeInPlaceRenderer;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\RepositoryModule\Annotation\DonutCache;
use BEAR\Resource\Annotation\Embed;
use BEAR\Resource\ResourceObject;

/** Embeds object-body-child, which depends on object-body-parent; object-body-parent -> c, read from a row its renderer rewrites before the child renders */
#[DonutCache]
class ObjectBodyParent extends ResourceObject
{
    #[Embed(rel: 'child', src: 'app://self/transitive/object-body-child?id={id}')]
    #[DependsOn(uri: 'app://self/transitive/c?id={cid}')]
    public function onGet(string $id): static
    {
        $this->body = new ArrayObject([['cid' => 'object-' . $id], 'child' => $this->body['child']]);
        $this->setRenderer(new FakeInPlaceRenderer());

        return $this;
    }
}
