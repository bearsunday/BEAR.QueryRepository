<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Log;

use Koriym\SemanticLogger\SemanticLoggerInterface;

/**
 * One request's log: its open-scope depth and the logger recording it
 *
 * @deprecated No longer used: the log modules record with one logger per process and flush it with {@see LogFlush}.
 */
final class Session
{
    public int $depth = 0;

    public function __construct(
        public readonly SemanticLoggerInterface $logger,
    ) {
    }
}
