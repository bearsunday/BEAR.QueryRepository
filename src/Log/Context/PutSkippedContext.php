<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Log\Context;

use Koriym\SemanticLogger\AbstractContext;

/**
 * Event: a miss was not followed by a put; `reason` says why (`error-code` also records the response `code`).
 */
final class PutSkippedContext extends AbstractContext
{
    public const string TYPE = 'put_skipped';
    public const string SCHEMA_URL = 'https://bearsunday.github.io/BEAR.QueryRepository/schemas/context/put_skipped.json';

    /** @param "etag-present"|"error-code"|"not-cacheable"|"unstorable"|"expired" $reason */
    public function __construct(
        public readonly string $uri,
        public readonly string $reason,
        public readonly int|null $code = null,
    ) {
    }
}
