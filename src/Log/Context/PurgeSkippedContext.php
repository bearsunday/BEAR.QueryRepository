<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Log\Context;

use Koriym\SemanticLogger\AbstractContext;

/** Event: a write left its own key alone (`reason`); `unmatched_query` means its query lacks a parameter onGet() requires, #[Purge]/#[Refresh] still run */
final class PurgeSkippedContext extends AbstractContext
{
    public const string TYPE = 'purge_skipped';
    public const string SCHEMA_URL = 'https://bearsunday.github.io/BEAR.QueryRepository/schemas/context/purge_skipped.json';
    public const string UNMATCHED_QUERY = 'unmatched_query';

    public function __construct(
        public readonly string $uri,
        public readonly string $reason,
    ) {
    }
}
