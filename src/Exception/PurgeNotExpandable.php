<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Exception;

use function implode;
use function sprintf;

/**
 * Thrown after a write when a #[Purge]/#[Refresh] variable in `{x}` or `{+x}` has no value in the body or the request
 *
 * The write has run, and the resource it wrote and the other declarations are purged. A CacheStoreException of the same
 * write is thrown in its place. Set the value in the body, or write the parameter as `{?key}`, which is left out of the URI
 * without a value.
 */
final class PurgeNotExpandable extends LogicException
{
    /** @param list<string> $missing */
    public function __construct(
        public readonly string $method,
        public readonly string $declaration,
        public readonly array $missing,
    ) {
        parent::__construct(sprintf('method %s, declaration %s, missing %s', $method, $declaration, implode(',', $missing)));
    }
}
