<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal;

use BEAR\Resource\ResourceObject;
use Closure;

/**
 * How far DependsOnTags has read the dependencies of the request being served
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
