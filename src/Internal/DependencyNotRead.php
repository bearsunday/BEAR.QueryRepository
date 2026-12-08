<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal;

use BEAR\QueryRepository\Exception\RuntimeException;

/**
 * What a dependency depends on cannot be read, so a response that depends on it would miss a purge
 *
 * @internal
 */
final class DependencyNotRead extends RuntimeException
{
}
