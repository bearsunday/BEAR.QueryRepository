<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Log\Context;

use JsonSerializable;
use Koriym\SemanticLogger\AbstractContext;
use Override;

/** Close of a manual_invalidate scope: whether the invalidation took everywhere; per-target detail is on the nested invalidate event */
final class ManualInvalidateResultContext extends AbstractContext implements JsonSerializable
{
    public const string TYPE = 'manual_invalidate_result';
    public const string SCHEMA_URL = 'https://bearsunday.github.io/BEAR.QueryRepository/schemas/context/manual_invalidate_result.json';

    public function __construct(
        public readonly bool $invalidated,
    ) {
    }

    /** @return array<string, mixed> */
    #[Override]
    public function jsonSerialize(): array
    {
        return ['result' => $this->invalidated ? 'invalidated' : 'failed'];
    }
}
