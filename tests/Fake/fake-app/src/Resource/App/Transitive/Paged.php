<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** paged -> c, the id of c read from the body; not cached */
class Paged extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/c?id={cid}')]
    public function onGet(int $page): static
    {
        $this->body = ['page' => $page, 'cid' => 'paged-' . $page];

        return $this;
    }
}
