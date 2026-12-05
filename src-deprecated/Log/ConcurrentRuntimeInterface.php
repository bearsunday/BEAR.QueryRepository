<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Log;

/**
 * Whether the host serves more than one request in a process
 *
 * @deprecated No longer used: the log modules record with one logger per process and flush it with {@see LogFlush}.
 */
interface ConcurrentRuntimeInterface
{
    public function isConcurrent(): bool;
}
