<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal;

use BEAR\Resource\ResourceInterface;
use BEAR\Resource\ResourceObject;

/** @internal */
interface DonutCompositionInterface
{
    /** Leaves the view, headers and code on $ro and each hole in $dependencies; a failed rendering throws, possibly leaving $ro partly written */
    public function recompose(ResourceInterface $resource, ResourceObject $ro, Dependencies $dependencies): void;

    /** @return list<string> the URI of each hole */
    public function holes(): array;
}
