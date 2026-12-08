<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\Resource\Annotation\Embed;
use BEAR\Resource\ResourceObject;

/** add-query-mid embeds c, whose id onGet() adds to the request; not cached */
class AddQueryMid extends ResourceObject
{
    #[Embed(rel: 'c', src: 'app://self/transitive/c')]
    public function onGet(string $id): static
    {
        $this->body['id'] = $id;
        $this->body['c']->addQuery(['id' => 'added-' . $id]);

        return $this;
    }
}
