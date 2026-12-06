<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Log\Context;

use Koriym\SemanticLogger\AbstractContext;

/** Open: a manual tag invalidation, emitted only when invalidateTags() is top-level; the outcome is on the close InvalidateContext */
final class ManualInvalidateContext extends AbstractContext
{
    public const string TYPE = 'manual_invalidate';
    public const string SCHEMA_URL = 'https://bearsunday.github.io/BEAR.QueryRepository/schemas/context/manual_invalidate.json';

    /** @param list<string> $tags */
    public function __construct(
        public readonly array $tags,
    ) {
    }
}
