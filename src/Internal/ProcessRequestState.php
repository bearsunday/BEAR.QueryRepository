<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal;

use BEAR\QueryRepository\RequestStateInterface;
use Closure;
use Override;

/**
 * The default RequestStateInterface, for a process that serves one request at a time
 *
 * @internal
 */
final class ProcessRequestState implements RequestStateInterface
{
    /** @var array<class-string, object> */
    private array $states = [];

    /**
     * @param class-string<T> $class
     * @param Closure(): T    $new
     *
     * @return T
     *
     * @template T of object
     */
    #[Override]
    public function of(string $class, Closure $new): object
    {
        /** @var T $state */
        $state = $this->states[$class] ??= $new();

        return $state;
    }
}
