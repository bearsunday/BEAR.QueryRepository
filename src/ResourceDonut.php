<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use ArrayAccess;
use BEAR\QueryRepository\Exception\CacheStoreException;
use BEAR\QueryRepository\Internal\Dependencies;
use BEAR\QueryRepository\Internal\DonutBody;
use BEAR\QueryRepository\Internal\DonutCompositionInterface;
use BEAR\QueryRepository\Internal\DonutRequest;
use BEAR\QueryRepository\Internal\DonutTemplate;
use BEAR\QueryRepository\Internal\TagSet;
use BEAR\Resource\AbstractRequest;
use BEAR\Resource\Request;
use BEAR\Resource\ResourceInterface;
use BEAR\Resource\ResourceObject;
use Throwable;

use function assert;
use function hash;
use function is_array;
use function is_iterable;
use function max;
use function rawurlencode;
use function serialize;
use function sprintf;
use function strtotime;
use function time;

/**
 * Donut cache resource state
 *
 * @internal
 */
final readonly class ResourceDonut
{
    // rawurlencode()'d reference: safe from HTML autoescaping
    private const string FORMAT = '[le2:%s]';

    public const string URI_REGEX = '/\[le2:([^\]]+)]/';

    public static function placeholder(string $reference): string
    {
        return sprintf(self::FORMAT, rawurlencode($reference));
    }

    /**
     * @param int|null     $sMaxAge     unused when $isPage is false
     * @param list<string> $storageTags invalidation tags of the donut template entry, without the application key
     */
    public function __construct(
        private DonutCompositionInterface $composition,
        public int|null $sMaxAge,
        public bool $isPage,
        private int|null $lastModified = null,
        private string|null $contentHash = null,
        private int|null $templateExpiresAt = null,
        private array $storageTags = [],
    ) {
    }

    /** A failure degrades the hit to a fresh run of the page */
    public function refresh(ResourceInterface $resource, ResourceObject $ro, Dependencies $dependencies): ResourceObject
    {
        try {
            $this->composition->recompose($resource, $ro, $dependencies);

            (new TagSet($this->getStorageTags()))->addTo($ro);

            $dependencies->addTo($ro);
        } catch (Throwable $e) {
            throw new CacheStoreException($e->getMessage(), 0, $e);
        }

        return $ro;
    }

    /** The Last-Modified to keep when the recomposed view is byte-identical to the recorded content, null otherwise (RFC 9110 §8.8.2) */
    public function getUnchangedLastModified(string $view): int|null
    {
        if ($this->contentHash === null || $this->lastModified === null) {
            return null;
        }

        return $this->contentHash === $this->hashContent($view) ? $this->lastModified : null;
    }

    public function withContentState(ResourceObject $ro): self
    {
        $lastModified = null;
        if (isset($ro->headers[Header::LAST_MODIFIED])) {
            $time = strtotime($ro->headers[Header::LAST_MODIFIED]);
            $lastModified = $time === false ? null : $time;
        }

        return new self(
            $this->composition,
            $this->sMaxAge,
            $this->isPage,
            $lastModified,
            $this->hashContent((string) $ro->view),
            $this->templateExpiresAt,
            $this->storageTags,
        );
    }

    /** @param list<string> $tags */
    public function withStorageState(int|null $ttl, array $tags): self
    {
        return new self(
            $this->composition,
            $this->sMaxAge,
            $this->isPage,
            $this->lastModified,
            $this->contentHash,
            $ttl !== null && $ttl > 0 ? time() + $ttl : null,
            $tags,
        );
    }

    public function getRemainingStorageTtl(): int|null
    {
        return $this->templateExpiresAt === null ? null : max(0, $this->templateExpiresAt - time());
    }

    /** @return list<string> */
    public function getStorageTags(): array
    {
        return $this->storageTags;
    }

    /** @return list<string> the URI of each request it embeds again */
    public function holes(): array
    {
        return $this->composition->holes();
    }

    private function hashContent(string $view): string
    {
        return hash('sha256', $view);
    }

    /** Renders with toString(): `(string) $ro` would swallow a render failure and store an empty template */
    public static function create(ResourceObject $ro, DonutRendererInterface $storage, Dependencies $dependencies, int|null $sMaxAge, bool $isPage): self
    {
        assert(is_iterable($ro->body) || $ro->body === null);
        $embeds = self::wrapEmbeds($ro, $storage, $dependencies);
        try {
            $donutTemplate = $ro->toString();
        } finally {
            self::restoreEmbeds($ro, $embeds);
        }

        foreach ($embeds as $embed) {
            if ($embed->isEncoded && is_array($ro->body)) {
                return self::ofBody($ro, $embeds, $dependencies, $sMaxAge, $isPage);
            }
        }

        $ro->view = $storage->render($donutTemplate);

        return new self(new DonutTemplate($donutTemplate, $ro->headers, $ro->code), $sMaxAge, $isPage);
    }

    /** @return array<array-key, DonutRequest> */
    private static function wrapEmbeds(ResourceObject $ro, DonutRendererInterface $storage, Dependencies $dependencies): array
    {
        if (! is_iterable($ro->body)) {
            return [];
        }

        $embeds = [];
        /**
         * @var array-key $key
         * @var mixed     $maybeRequest
         */
        foreach ($ro->body as $key => &$maybeRequest) {
            if ($maybeRequest instanceof AbstractRequest) {
                $maybeRequest = $embeds[$key] = new DonutRequest($maybeRequest, $storage, $dependencies);
            }
        }

        unset($maybeRequest);

        return $embeds;
    }

    /** @param array<array-key, DonutRequest> $embeds */
    private static function restoreEmbeds(ResourceObject $ro, array $embeds): void
    {
        if (is_array($ro->body) || $ro->body instanceof ArrayAccess) {
            foreach ($embeds as $key => $embed) {
                $ro->body[$key] = $embed->request;
            }
        }
    }

    /**
     * Stores the body instead of a template, for a renderer that prints no placeholder for an embedded request (JSON)
     *
     * @param array<array-key, DonutRequest> $embeds
     */
    private static function ofBody(ResourceObject $ro, array $embeds, Dependencies $dependencies, int|null $sMaxAge, bool $isPage): self
    {
        assert(is_array($ro->body));
        $body = $ro->body;
        $references = [];
        foreach ($embeds as $key => $embed) {
            $body[$key] = null;
            $references[$key] = $embed->request->toUri();
        }

        // Fails here, before anything is written or purged, if the body cannot serialize
        serialize($body);
        // A non-Request (bear/async's AsyncRequest) yields its resource only when invoked: invoke once, before rendering
        $invoked = [];
        foreach ($embeds as $key => $embed) {
            if (! $embed->request instanceof Request) {
                $invoked[$key] = ($embed->request)();
            }
        }

        $ro->view = null;
        $ro->toString();
        foreach ($embeds as $key => $embed) {
            // After rendering: nested embeds have run by now
            $dependencies->hole($invoked[$key] ?? DonutRequest::resultOf($embed->request));
        }

        return new self(new DonutBody($body, $references, $ro->headers, $ro->code), $sMaxAge, $isPage);
    }
}
