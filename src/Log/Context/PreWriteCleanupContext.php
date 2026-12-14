<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Log\Context;

use Koriym\SemanticLogger\AbstractContext;

/** Marks the invalidate that follows as pre-write cleanup of the entry a write replaces; none for an empty slot */
final class PreWriteCleanupContext extends AbstractContext
{
    public const string TYPE = 'pre_write_cleanup';
    public const string SCHEMA_URL = 'https://bearsunday.github.io/BEAR.QueryRepository/schemas/context/pre_write_cleanup.json';

    public function __construct(
        public readonly string $uri,
    ) {
    }
}
