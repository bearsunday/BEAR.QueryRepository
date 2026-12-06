<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal;

use Override;
use Ray\Aop\AbstractMatcher;
use ReflectionClass;
use ReflectionMethod;

use function in_array;
use function strtolower;

/**
 * Matches onPut, onPost, onPatch and onDelete; it matches no class
 *
 * @internal
 */
final class UnsafeMethodMatcher extends AbstractMatcher
{
    private const string POST = 'onpost';

    private const array WRITES = ['onput', self::POST, 'onpatch', 'ondelete'];

    public function isPost(ReflectionMethod $method): bool
    {
        return strtolower($method->name) === self::POST;
    }

    /** {@inheritDoc} */
    #[Override]
    public function matchesClass(ReflectionClass $class, array $arguments): bool
    {
        return false;
    }

    /** {@inheritDoc} */
    #[Override]
    public function matchesMethod(ReflectionMethod $method, array $arguments): bool
    {
        return in_array(strtolower($method->name), self::WRITES, true);
    }
}
