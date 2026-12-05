<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Log\Context;

use JsonSerializable;
use Koriym\SemanticLogger\AbstractContext;
use Override;

/**
 * Close of a manual_store scope: whether the resource was stored.
 *
 * `false`/"failed" also covers a write refused outright, unstorable or expired:
 * no save_value/save_view/save_donut/save_donut_view was even attempted, and the nested
 * put_skipped{reason} in the same scope names which.
 */
final class ManualStoreResultContext extends AbstractContext implements JsonSerializable
{
    public const string TYPE = 'manual_store_result';
    public const string SCHEMA_URL = 'https://bearsunday.github.io/BEAR.QueryRepository/schemas/context/manual_store_result.json';

    public function __construct(
        public readonly bool $stored,
    ) {
    }

    /** @return array<string, mixed> */
    #[Override]
    public function jsonSerialize(): array
    {
        return ['result' => $this->stored ? 'stored' : 'failed'];
    }
}
