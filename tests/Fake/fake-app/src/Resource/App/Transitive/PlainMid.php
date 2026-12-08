<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\QueryRepository\Header;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** plain-mid -> c, the id of c read from the body, and a key it sets itself; not cached */
class PlainMid extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/c?id={cid}')]
    public function onGet(string $id): static
    {
        $this->headers[Header::SURROGATE_KEY] = 'plain-mid-key';
        $this->body = ['id' => $id, 'cid' => 'plain-' . $id];

        return $this;
    }
}
