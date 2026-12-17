<?php

declare(strict_types=1);

namespace BEAR\RepositoryModule\Annotation;

use Attribute;

/**
 * Sets `Cache-Control: private, no-store, no-cache, must-revalidate` on an onGet() response, whatever its status
 *
 * A resource stored by #[Cacheable], #[CacheableResponse] or #[DonutCache] throws UnstorableDeclaration.
 *
 * @see https://bearsunday.github.io/manuals/1.0/en/cache.html#do-not-cache
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class NoHttpCache extends AbstractCacheControl
{
    public function __toString(): string
    {
        return 'private, no-store, no-cache, must-revalidate';
    }
}
