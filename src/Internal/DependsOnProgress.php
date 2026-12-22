<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal;

use BEAR\Resource\ResourceObject;
use Closure;

/**
 * How far DependsOnTags has read the dependencies of what is being stored
 *
 * @psalm-type Returned = array{ro: ResourceObject, keys: list<string>, declared: list<string>, embedded: list<string>|null}
 * @internal
 */
final class DependsOnProgress
{
    /** @var array<string, Returned|true> by locator, what a resource being stored returned, or true while it is run; neither is run again */
    public array $inProgress = [];

    /** @var array<string, ResourceObject> by locator, what each URI run returned */
    public array $ran = [];
    private int $depth = 0;
    private bool $ended = false;

    /** @param self|null $ancestor the progress of the coroutine that started this one */
    public function __construct(
        private self|null $ancestor,
    ) {
    }

    /**
     * What is in progress here or in an ancestor, as the ancestor has it now: a cycle that crosses coroutines ends, and nothing outlives the ancestor's walk
     *
     * @return Returned|true|null
     */
    public function inProgressOf(string $id): array|bool|null
    {
        for ($progress = $this; $progress !== null; $progress = $progress->liveAncestor()) {
            if (isset($progress->inProgress[$id])) {
                return $progress->inProgress[$id];
            }
        }

        return null;
    }

    /** Called when the coroutine ends: what it started no longer reads this, so a line of coroutines that each start the next stays short */
    public function end(): void
    {
        $this->ended = true;
        $this->liveAncestor();
    }

    private function liveAncestor(): self|null
    {
        $ancestor = $this->ancestor;
        while ($ancestor !== null && $ancestor->ended) {
            $ancestor = $ancestor->ancestor;
        }

        return $this->ancestor = $ancestor;
    }

    /**
     * A URI run during the walk is not run again until the outermost walk returns.
     *
     * @param Closure(): T $walk
     *
     * @return T
     *
     * @template T
     */
    public function walk(Closure $walk): mixed
    {
        $this->depth++;
        try {
            return $walk();
        } finally {
            $this->depth--;
            if ($this->depth === 0) {
                $this->ran = [];
            }
        }
    }
}
