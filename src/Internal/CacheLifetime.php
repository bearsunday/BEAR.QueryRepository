<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal;

use BEAR\QueryRepository\Exception\ExpireAtKeyNotExists;
use BEAR\QueryRepository\Expiry;
use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\Resource\ResourceObject;

use function is_array;
use function max;
use function sprintf;
use function strtotime;
use function time;

/** @internal */
final readonly class CacheLifetime
{
    public int $ttl;

    /** @param 'short'|'medium'|'long'|'never'|null $expiry */
    private function __construct(
        int $seconds,
        public string|null $expiry = null,
        public int|null $expirySecond = null,
        public string|null $expiryAt = null,
    ) {
        $this->ttl = max(0, $seconds);
    }

    public static function from(ResourceObject $ro, Cacheable $cacheable, Expiry $expiry): self
    {
        $field = $cacheable->expiryAt;
        if ($field !== '') {
            if (! is_array($ro->body) || ! isset($ro->body[$field])) {
                throw new ExpireAtKeyNotExists(sprintf('%s::%s', $ro::class, $field));
            }

            /** @var string $deadline */
            $deadline = $ro->body[$field];

            return new self((int) strtotime($deadline) - time(), expiryAt: $field);
        }

        if ($cacheable->expirySecond !== 0) {
            return new self($cacheable->expirySecond, expirySecond: $cacheable->expirySecond);
        }

        return new self($expiry->getTime($cacheable->expiry), expiry: $cacheable->expiry);
    }

    public function isExpired(): bool
    {
        return $this->expiryAt !== null && $this->ttl === 0;
    }

    /** The never preset can resolve to a finite storage TTL. */
    public function requiresRevalidation(): bool
    {
        return $this->expiry === 'never';
    }
}
