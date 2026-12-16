<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Log\Context;

use BEAR\Resource\ResourceObject;
use Koriym\SemanticLogger\AbstractContext;

/**
 * Event: an embedded child its cached parent does not depend on; `reason` is what its body showed at write time.
 */
final class DependencySkippedContext extends AbstractContext
{
    public const string TYPE = 'dependency_skipped';
    public const string SCHEMA_URL = 'https://bearsunday.github.io/BEAR.QueryRepository/schemas/context/dependency_skipped.json';
    public const string NO_BODY = 'no_body';

    public function __construct(
        public readonly string $parent,
        public readonly string $child,
        public readonly string $reason,
    ) {
    }

    public static function of(ResourceObject $parent, ResourceObject $child): self
    {
        return new self((string) $parent->uri, (string) $child->uri, self::NO_BODY);
    }
}
