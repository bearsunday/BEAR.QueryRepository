<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use ArrayAccess;
use BEAR\QueryRepository\Exception\CacheStoreException;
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
    // The reference is rawurlencode()'d: percent-encoding leaves no '&', '<', '>', '"' or '\'' for an HTML renderer's
    // autoescaping to change, so the placeholder reads the same echoed raw or through Twig's `{{ hole }}`
    private const FORMAT = '[le2:%s]';

    public const URI_REGEX = '/\[le2:([^\]]+)]/';

    /**
     * Build the placeholder DonutRequest::__toString() embeds and DonutRenderer matches
     */
    public static function placeholder(string $reference): string
    {
        return sprintf(self::FORMAT, rawurlencode($reference));
    }

    /**
     * @param int|null     $sMaxAge      CDN lifetime and stored lifetime of the page view; unused by a template-only donut
     * @param int|null     $lastModified Time when the composed content last actually changed
     * @param list<string> $storageTags  Invalidation tags of the donut template entry, without the application key the storage adds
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

    /** Answers the page again from what was stored. Whatever fails on the way degrades the hit to a fresh run of the page. */
    public function refresh(ResourceInterface $resource, ResourceObject $ro, Dependencies $dependencies): ResourceObject
    {
        try {
            $this->composition->recompose($resource, $ro, $dependencies);

            // The stored headers lack the group tag; add the stored tags.
            (new TagSet($this->getStorageTags()))->addTo($ro);

            $dependencies->addTo($ro);
        } catch (Throwable $e) {
            throw new CacheStoreException(previous: $e);
        }

        return $ro;
    }

    /**
     * Return the Last-Modified time to carry over when the refreshed content is
     * byte-identical to the content recorded with this donut, null otherwise.
     *
     * RFC 9110 §8.8.2 defines Last-Modified as the time the representation was
     * last changed, so a recomposition that yields identical content must keep
     * the original value instead of advancing it to the recomposition time.
     */
    public function getUnchangedLastModified(string $view): int|null
    {
        if ($this->contentHash === null || $this->lastModified === null) {
            return null;
        }

        return $this->contentHash === $this->hashContent($view) ? $this->lastModified : null;
    }

    /**
     * Return a copy that records the content hash and the Last-Modified time of the given RO
     */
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

    /**
     * Return a copy that records the original storage lifetime and invalidation tags
     *
     * @param list<string> $tags
     */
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

    /**
     * Return the remaining explicit template TTL, null when no explicit TTL was set
     */
    public function getRemainingStorageTtl(): int|null
    {
        return $this->templateExpiresAt === null ? null : max(0, $this->templateExpiresAt - time());
    }

    /** @return list<string> */
    public function getStorageTags(): array
    {
        return $this->storageTags;
    }

    private function hashContent(string $view): string
    {
        return hash('sha256', $view);
    }

    /**
     * Renders via `toString()`, not `(string) $ro`, which swallows a render failure into
     * an `E_USER_WARNING` and `''` - that would store an empty template for every later visitor.
     */
    public static function create(ResourceObject $ro, DonutRendererInterface $storage, Dependencies $dependencies, int|null $sMaxAge, bool $isPage): self
    {
        // A resource with nothing to return leaves its body null - a 204 typically does, while
        // an #[Embed] would have made it an array - and a null body holds no embedded request
        // to wrap. It is composed as an empty one rather than refused.
        assert(is_iterable($ro->body) || $ro->body === null);
        $embeds = self::wrapEmbeds($ro, $storage, $dependencies);
        try {
            $donutTemplate = $ro->toString();
        } catch (Throwable $e) {
            self::restoreEmbeds($ro, $embeds);

            throw $e;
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
            if ($maybeRequest instanceof DonutRequest) {
                $maybeRequest = $maybeRequest->request;
            }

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
     * A renderer that encodes an embedded request as JSON prints no placeholder for it. The page is stored as the body
     * it returned and rendered again on each hit with those requests put back, so it shows what it shows without the donut.
     *
     * @param array<array-key, DonutRequest> $embeds
     */
    private static function ofBody(ResourceObject $ro, array $embeds, Dependencies $dependencies, int|null $sMaxAge, bool $isPage): self
    {
        assert(is_array($ro->body));
        $body = $ro->body;
        $references = [];
        foreach ($embeds as $key => $embed) {
            $ro->body[$key] = $embed->request;
            $body[$key] = null;
            $references[$key] = $embed->request->toUri();
        }

        // The body is what the store keeps, so it must serialize: a refusal surfaces here, before anything is written or purged
        serialize($body);
        // A request that is not a Request, such as bear/async's AsyncRequest, hands out its resource only when invoked.
        // Invoked before the renderer reads it, it is rendered from that run and not run a second time.
        $invoked = [];
        foreach ($embeds as $key => $embed) {
            if (! $embed->request instanceof Request) {
                $invoked[$key] = ($embed->request)();
            }
        }

        $ro->view = null;
        $ro->toString();
        foreach ($embeds as $key => $embed) {
            // After rendering: what a request passes up from the requests it embeds itself is known once those have run
            $dependencies->hole($invoked[$key] ?? DonutRequest::resultOf($embed->request));
        }

        return new self(new DonutBody($body, $references, $ro->headers, $ro->code), $sMaxAge, $isPage);
    }
}
