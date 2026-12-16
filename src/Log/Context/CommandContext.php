<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Log\Context;

use Koriym\SemanticLogger\AbstractContext;

/**
 * Open: a write/command scope (#[Refresh]/#[Purge]/#[PurgeAll]); purges nest under it.
 */
final class CommandContext extends AbstractContext
{
    public const string TYPE = 'command';
    public const string SCHEMA_URL = 'https://bearsunday.github.io/BEAR.QueryRepository/schemas/context/command.json';

    /** @param list<array{class: string, uri?: string}> $annotations a #[PurgeAll] has no uri */
    public function __construct(
        public readonly string $method,
        public readonly array $annotations,
    ) {
    }
}
