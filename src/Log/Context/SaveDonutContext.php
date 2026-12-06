<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Log\Context;

use Koriym\SemanticLogger\AbstractContext;

/**
 * Event: a donut structure (template) was stored.
 */
final class SaveDonutContext extends AbstractContext
{
    public const string TYPE = 'save_donut';
    public const string SCHEMA_URL = 'https://bearsunday.github.io/BEAR.QueryRepository/schemas/context/save_donut.json';

    /** @param list<string> $tags */
    public function __construct(
        public readonly string $uri,
        public readonly array $tags,
        public readonly int|null $requestedTtl,
        public readonly bool $saved,
    ) {
    }
}
