<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\Code;
use BEAR\Resource\ResourceObject;

/** unavailable-mid names c from a body its 503 does not hold; not cached */
class UnavailableMid extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/c?id={cid}')]
    public function onGet(string $id): static
    {
        $this->code = Code::SERVICE_UNAVAILABLE;
        $this->body = ['message' => "unavailable-mid {$id} is unavailable"];

        return $this;
    }
}
