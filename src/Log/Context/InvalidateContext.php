<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Log\Context;

use JsonSerializable;
use Koriym\SemanticLogger\AbstractContext;
use Override;

/**
 * Event: tag invalidation outcome across the local pool and the CDN purger.
 *
 * `cdn` is "skipped" when the bound purger is NullPurger.
 */
final class InvalidateContext extends AbstractContext implements JsonSerializable
{
    public const string TYPE = 'invalidate';
    public const string SCHEMA_URL = 'https://bearsunday.github.io/BEAR.QueryRepository/schemas/context/invalidate.json';

    /**
     * @param list<string>                $tags
     * @param "purged"|"failed"|"skipped" $cdnStatus
     */
    public function __construct(
        public readonly array $tags,
        public readonly bool $roPoolInvalidated,
        public readonly string $cdnStatus,
        public readonly float $durationMs,
    ) {
    }

    /** @return array<string, mixed> */
    #[Override]
    public function jsonSerialize(): array
    {
        return [
            'tags' => $this->tags,
            'roPool' => $this->roPoolInvalidated ? 'invalidated' : 'failed',
            'cdn' => $this->cdnStatus,
            'durationMs' => $this->durationMs,
        ];
    }
}
