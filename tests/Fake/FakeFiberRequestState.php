<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use Closure;
use Fiber;
use Override;
use WeakMap;

/** Each fiber serves one request */
final class FakeFiberRequestState implements RequestStateInterface
{
    /** @var WeakMap<object, array<class-string, object>> */
    private WeakMap $states;

    public function __construct()
    {
        $this->states = new WeakMap();
    }

    /** @inheritDoc */
    #[Override]
    public function of(string $class, Closure $new): object
    {
        $request = Fiber::getCurrent() ?? $this;
        $state = $this->states[$request][$class] ?? null;
        if ($state instanceof $class) {
            return $state;
        }

        $state = $new();
        $this->states[$request] = [...$this->states[$request] ?? [], $class => $state];

        return $state;
    }
}
