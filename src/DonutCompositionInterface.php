<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\Resource\ResourceInterface;
use BEAR\Resource\ResourceObject;

/**
 * How a stored donut page is put together again on a hit
 *
 * @internal
 */
interface DonutCompositionInterface
{
    /**
     * Leaves the page's view, headers and code on $ro, and each hole it reads in $dependencies
     *
     * A failed rendering throws and may leave $ro partly written; it never yields an empty view.
     */
    public function recompose(ResourceInterface $resource, ResourceObject $ro, Dependencies $dependencies): void;
}
