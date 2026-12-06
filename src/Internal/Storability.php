<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal;

/**
 * Whether a write may put the response in the shared pool, and whether a CDN may be given a lifetime for it
 *
 * @internal
 */
enum Storability
{
    case Shared;

    /** Not stored, and its CDN-facing headers are stripped */
    case Unstorable;

    /** A #[Cacheable] expiryAt already past: not stored, stripped as Unstorable, and answered with no-store */
    case Expired;
}
