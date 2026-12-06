<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Log\Context;

use Koriym\SemanticLogger\AbstractContext;

/** Open: a manual store of a resource, emitted only when put() is top-level */
final class ManualStoreContext extends AbstractContext
{
    public const string TYPE = 'manual_store';
    public const string SCHEMA_URL = 'https://bearsunday.github.io/BEAR.QueryRepository/schemas/context/manual_store.json';

    public function __construct(
        public readonly string $uri,
    ) {
    }
}
