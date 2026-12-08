<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\Code;
use BEAR\Resource\ResourceObject;

/** error-mid names c from a body its 404 does not hold; not cached */
class ErrorMid extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/c?id={cid}')]
    public function onGet(string $id): static
    {
        $this->code = Code::NOT_FOUND;
        $this->body = ['message' => "error-mid {$id} is not found"];

        return $this;
    }
}
