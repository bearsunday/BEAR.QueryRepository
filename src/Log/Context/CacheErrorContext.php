<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Log\Context;

use Koriym\SemanticLogger\AbstractContext;

/**
 * Event: a failure raised on the cache read or write path.
 *
 * `exceptionClass` says what failed: the write side also wraps template rendering and CDN purgers.
 */
final class CacheErrorContext extends AbstractContext
{
    public const string TYPE = 'cache_error';
    public const string SCHEMA_URL = 'https://bearsunday.github.io/BEAR.QueryRepository/schemas/context/cache_error.json';

    /** @param "read"|"write" $operation */
    public function __construct(
        public readonly string $uri,
        public readonly string $operation,
        public readonly string $error,
        public readonly string|null $exceptionClass = null,
    ) {
    }
}
