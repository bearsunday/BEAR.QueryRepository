<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Log\Context;

use Koriym\SemanticLogger\AbstractContext;

/**
 * Close/event: a cache lookup hit at the given layer.
 */
final class CacheHitContext extends AbstractContext
{
    public const string TYPE = 'cache_hit';
    public const string SCHEMA_URL = 'https://bearsunday.github.io/BEAR.QueryRepository/schemas/context/cache_hit.json';

    /** @param float|null $durationMs wall time from scope opening to this close; null on a bare event */
    public function __construct(
        public readonly string $layer,
        public readonly float|null $durationMs = null,
    ) {
    }
}
