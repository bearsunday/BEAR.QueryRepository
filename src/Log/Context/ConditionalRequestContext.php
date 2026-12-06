<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Log\Context;

use Koriym\SemanticLogger\AbstractContext;

/**
 * Open: a conditional request presented a validator (If-None-Match).
 *
 * Closes as cache_hit/cache_miss at layer `etag`; a hit is the 304 decision.
 */
final class ConditionalRequestContext extends AbstractContext
{
    public const string TYPE = 'conditional_request';
    public const string SCHEMA_URL = 'https://bearsunday.github.io/BEAR.QueryRepository/schemas/context/conditional_request.json';

    public function __construct(
        public readonly string $ifNoneMatch,
    ) {
    }
}
