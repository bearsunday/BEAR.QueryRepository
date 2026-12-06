<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Log\Context;

use Koriym\SemanticLogger\AbstractContext;

/**
 * Event: the cache backend refused an operation and the adapter swallowed it.
 *
 * symfony/cache adapters never throw, so a dead store reads like a cold one; only the pool key is known here.
 */
final class PoolErrorContext extends AbstractContext
{
    public const string TYPE = 'pool_error';
    public const string SCHEMA_URL = 'https://bearsunday.github.io/BEAR.QueryRepository/schemas/context/pool_error.json';

    /** @param 'read'|'write'|'unknown' $operation */
    public function __construct(
        public readonly string $key,
        public readonly string $operation,
        public readonly string $error,
        public readonly string $exceptionClass,
    ) {
    }
}
