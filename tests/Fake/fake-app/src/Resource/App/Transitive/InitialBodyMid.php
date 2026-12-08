<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** initial-body-mid -> c, the id of c read from the body, which starts with a placeholder; not cached */
class InitialBodyMid extends ResourceObject
{
    /** @var array<string, string> */
    public $body = ['cid' => 'placeholder'];

    #[DependsOn(uri: 'app://self/transitive/c?id={cid}')]
    public function onGet(string $id): static
    {
        $this->body = ['id' => $id, 'cid' => 'initial-' . $id];

        return $this;
    }
}
