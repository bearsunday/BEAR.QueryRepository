<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Log\Context;

use Koriym\SemanticLogger\AbstractContext;

/**
 * Event: the response of `parent` is sent with `no-store` and not stored, as what `dependency` depends on cannot be read; `reason` says why.
 */
final class DependencyNotReadContext extends AbstractContext
{
    public const string TYPE = 'dependency_not_read';
    public const string SCHEMA_URL = 'https://bearsunday.github.io/BEAR.QueryRepository/schemas/context/dependency_not_read.json';

    public function __construct(
        public readonly string $parent,
        public readonly string $dependency,
        public readonly string $reason,
    ) {
    }
}
