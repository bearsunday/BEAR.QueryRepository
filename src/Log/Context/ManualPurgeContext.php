<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Log\Context;

use Koriym\SemanticLogger\AbstractContext;

/** Open: a manual purge of a URI, emitted only when the purge is top-level */
final class ManualPurgeContext extends AbstractContext
{
    public const string TYPE = 'manual_purge';
    public const string SCHEMA_URL = 'https://bearsunday.github.io/BEAR.QueryRepository/schemas/context/manual_purge.json';

    public function __construct(
        public readonly string $uri,
    ) {
    }
}
