<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use Closure;

/**
 * What this package keeps while it serves one request
 *
 * A host that serves several requests at once in one process, such as a Swoole coroutine server, binds its own.
 * A coroutine a request starts belongs to that request. A call made outside any request, such as at boot or from a timer, is answered too.
 */
interface RequestStateInterface
{
    /**
     * @param class-string<T> $class
     * @param Closure(): T    $new   makes the object of a request that has none yet
     *
     * @return T the same object on each call made while one request is served, and another for a request served at the same time
     *
     * @template T of object
     */
    public function of(string $class, Closure $new): object;
}
