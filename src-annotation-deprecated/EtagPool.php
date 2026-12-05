<?php

declare(strict_types=1);

namespace BEAR\RepositoryModule\Annotation;

use Attribute;
use Ray\Di\Di\Qualifier;

/**
 * Read by nothing: a stored entry holds its own ETag. Remove a binding of it.
 *
 * Carries no deprecation tag: Psalm at errorLevel 1 fails an application that still binds it with DeprecatedClass.
 */
#[Attribute(Attribute::TARGET_PARAMETER)]
#[Qualifier]
final class EtagPool
{
}
