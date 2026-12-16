<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Exception;

use function implode;
use function sprintf;

/**
 * Thrown after a write when a #[Purge]/#[Refresh] variable outside `{?…}` and `{&…}` has no value in the body or the request
 *
 * The write has run and nothing is purged. Set the value in the body, or move the variable into `{?…}`, which leaves it out of the URI.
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
