<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Exception;

use function implode;
use function sprintf;

/** Thrown when a #[Purge]/#[Refresh] template, before its write, or a #[DependsOn] template, when it is read, lacks a required onGet() parameter of the resource it names */
final class TemplateLacksRequiredParameter extends LogicException
{
    /** @param list<string> $missing */
    public function __construct(
        public readonly string $method,
        public readonly string $declaration,
        public readonly array $missing,
    ) {
        parent::__construct(sprintf('method %s, declaration %s, missing %s', $method, $declaration, implode(',', $missing)));
    }
}
