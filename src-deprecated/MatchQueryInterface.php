<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\Resource\ResourceObject;

/** @deprecated Internal query matching is not a public extension point; will be removed in 2.0 */
interface MatchQueryInterface
{
    /** @return array<string, mixed> */
    public function __invoke(ResourceObject $ro): array;
}
