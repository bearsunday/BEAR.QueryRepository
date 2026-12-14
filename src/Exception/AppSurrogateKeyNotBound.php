<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Exception;

use function sprintf;

/**
 * Thrown before a write marked #[PurgeAll] when no application key is bound
 *
 * Install AppSurrogateKeyModule.
 */
final class AppSurrogateKeyNotBound extends LogicException
{
    public function __construct(
        public readonly string $method,
    ) {
        parent::__construct(sprintf('method %s, #[PurgeAll] needs AppSurrogateKeyModule', $method));
    }
}
