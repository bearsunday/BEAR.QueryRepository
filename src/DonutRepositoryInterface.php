<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\Resource\ResourceObject;

interface DonutRepositoryInterface
{
    public function get(ResourceObject $ro): ResourceObject|null;

    /**
     * Caches the entire donut and gives cache headers (Cdn-Cache-Control, ETag, Age)
     *
     * @param ?int $ttl     TTL for the donut (not for donut-hole)
     * @param ?int $sMaxAge TTL, used as `max-age` in CDN cache control
     */
    public function putStatic(ResourceObject $ro, int|null $ttl = null, int|null $sMaxAge = null): ResourceObject;

    /** Caches the donut and the hole individually, not the whole, and gives no cache headers */
    public function putDonut(ResourceObject $ro, int|null $donutTtl): ResourceObject;

    /** @param list<string> $tags */
    public function invalidateTags(array $tags): void;
}
