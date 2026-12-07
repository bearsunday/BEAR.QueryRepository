<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\QueryRepository\Header;
use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** private-b -> c, read from the body; private, so never stored */
#[Cacheable]
class PrivateB extends ResourceObject
{
    public static int $runs = 0;

    #[DependsOn(uri: 'app://self/transitive/c?id={cid}')]
    public function onGet(string $id): static
    {
        self::$runs++;
        $this->headers[Header::CACHE_CONTROL] = 'private';
        $this->body = ['id' => $id, 'cid' => 'private-' . $id];

        return $this;
    }
}
