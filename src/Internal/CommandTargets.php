<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal;

use BEAR\QueryRepository\Exception\PurgeNotExpandable;
use BEAR\Resource\Uri;

/**
 * The URIs a write method's #[Purge], #[Refresh] and #[Link(rel: 'collection')] declarations target
 *
 * @internal
 */
final readonly class CommandTargets
{
    /**
     * @param list<Uri>               $purge         #[Purge]/#[Refresh] URIs, then #[Link(rel: 'collection')] URIs
     * @param list<Uri>               $refresh       #[Refresh] URIs to read again after every purge
     * @param PurgeNotExpandable|null $notExpandable the first declaration left out of $purge and $refresh, thrown once they are done
     */
    public function __construct(
        public array $purge,
        public array $refresh,
        public PurgeNotExpandable|null $notExpandable,
    ) {
    }
}
