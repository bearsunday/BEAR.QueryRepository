<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\QueryRepository\Exception\CacheStoreException;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;
use RuntimeException;

/** throw-mid -> c, read from a body it never returns */
class ThrowMid extends ResourceObject
{
    public const STORE_FAILURE = 'store-failure';

    #[DependsOn(uri: 'app://self/transitive/c?id={cid}')]
    public function onGet(string $id): static
    {
        $message = 'throw-mid ' . $id;

        throw $id === self::STORE_FAILURE ? new CacheStoreException($message) : new RuntimeException($message);
    }
}
