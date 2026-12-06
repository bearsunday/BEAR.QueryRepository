<?php

declare(strict_types=1);

namespace BEAR\RepositoryModule\Annotation;

use Attribute;

/**
 * Invalidates the application key after the method runs: every entry this package stores, page:// and app:// alike, on the
 * server and on the CDN
 *
 * For a write that changes what every page shows, such as site-wide settings. A resource that depends on another is
 * declared with #[Embed], #[DependsOn] or #[Purge] instead. Requires AppSurrogateKeyModule; without it the write throws
 * before it runs. Only onPost(), onPut(), onPatch() and onDelete() run it, for a response below 400.
 *
 * Example:
 * ```php
 * #[PurgeAll]
 * public function onPut(array $siteSetting): static
 * {
 *     // ...
 * }
 * ```
 */
#[Attribute(Attribute::TARGET_METHOD)]
final class PurgeAll
{
}
