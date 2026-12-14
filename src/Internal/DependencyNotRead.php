<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal;

use BEAR\QueryRepository\Exception\RuntimeException;
use Throwable;

use function sprintf;

/**
 * What a dependency depends on cannot be read, so a response that depends on it would miss a purge
 *
 * @internal
 */
final class DependencyNotRead extends RuntimeException
{
    public function __construct(
        public readonly string $uri,
        public readonly string $reason,
        Throwable|null $previous = null,
    ) {
        parent::__construct(sprintf('%s: %s', $uri, $reason), 0, $previous);
    }

    public static function thrown(string $uri, Throwable $e): self
    {
        return new self($uri, sprintf('%s: %s', $e::class, $e->getMessage()), $e);
    }
}
