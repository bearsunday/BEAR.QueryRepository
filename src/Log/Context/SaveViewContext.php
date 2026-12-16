<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Log\Context;

use Koriym\SemanticLogger\AbstractContext;

/**
 * Event: a rendered resource view was stored.
 */
final class SaveViewContext extends AbstractContext
{
    public const string TYPE = 'save_view';
    public const string SCHEMA_URL = 'https://bearsunday.github.io/BEAR.QueryRepository/schemas/context/save_view.json';

    /** @param list<string> $tags */
    public function __construct(
        public readonly string $uri,
        public readonly array $tags,
        public readonly int|null $requestedTtl,
        public readonly bool $saved,
    ) {
    }
}
