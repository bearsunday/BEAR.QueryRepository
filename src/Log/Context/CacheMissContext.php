<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Log\Context;

use Koriym\SemanticLogger\AbstractContext;

/**
 * Close/event: a cache lookup miss at the given layer.
 */
final class CacheMissContext extends AbstractContext
{
    public const string TYPE = 'cache_miss';
    public const string SCHEMA_URL = 'https://bearsunday.github.io/BEAR.QueryRepository/schemas/context/cache_miss.json';

    /** @param float|null $durationMs null on a bare event, which has no scope to time */
    public function __construct(
        public readonly string $layer,
        public readonly float|null $durationMs = null,
    ) {
    }
}
