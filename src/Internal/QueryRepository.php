<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal;

use BEAR\QueryRepository\Expiry;
use BEAR\QueryRepository\Header;
use BEAR\QueryRepository\Log\Context\CachePolicyContext;
use BEAR\QueryRepository\Log\Context\ManualPurgeContext;
use BEAR\QueryRepository\Log\Context\ManualPurgeResultContext;
use BEAR\QueryRepository\Log\Context\ManualStoreContext;
use BEAR\QueryRepository\Log\Context\ManualStoreResultContext;
use BEAR\QueryRepository\Log\Context\PurgeContext;
use BEAR\QueryRepository\QueryRepositoryInterface;
use BEAR\QueryRepository\ResourceState;
use BEAR\QueryRepository\ResourceStorageInterface;
use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\HttpCache;
use BEAR\Resource\AbstractUri;
use BEAR\Resource\ResourceObject;
use Override;
use ReflectionClass;
use Throwable;

use function array_diff_assoc;
use function array_replace;
use function serialize;
use function time;

/** @internal */
final readonly class QueryRepository implements QueryRepositoryInterface
{
    public function __construct(
        private CacheLogScope $log,
        private HeaderSetter $headerSetter,
        private ResourceStorageInterface $storage,
        private Expiry $expiry,
        private CacheDependencyCollector $dependencyCollector,
        private CacheTags $cacheTags,
        private DeclaredCacheControl $declaredCacheControl,
        private ReplacedEntry $replacedEntry,
        private ResourceBodyEvaluator $evaluateBody,
    ) {
    }

    /** {@inheritDoc} */
    #[Override]
    public function put(ResourceObject $ro)
    {
        return $this->log->manual(new ManualStoreContext((string) $ro->uri), ManualStoreResultContext::class, fn (): bool => $this->doPut($ro));
    }

    private function doPut(ResourceObject $ro): bool
    {
        if ($ro->code === 200) {
            $this->dependencyCollector->collect($ro);
        }

        $this->cacheTags->tagHeader($ro);

        $cacheable = $this->getCacheableAnnotation($ro);
        $httpCache = $this->declaredCacheControl->httpCache($ro);
        $storesView = $cacheable?->type === 'view';
        if ($storesView) {
            // The view is the entry, so a failed rendering fails the write
            $ro->toString();
        }

        $lifetime = $this->lifetime($ro, $cacheable);
        $ttl = $lifetime->ttl ?? 0;
        $storability = $this->storability($ro, $lifetime);
        if ($storability === Storability::Shared) {
            // Serialize first: a refusal must surface before the cleanup purges the entry and its dependents
            serialize(($this->evaluateBody)($ro->body));
        }

        $ofRendering = $storesView || $storability !== Storability::Shared ? [] : $this->renderValue($ro, $httpCache);
        try {
            $this->headerSetter->entry($ro, $storability, $this->clientCacheControl($lifetime), $httpCache);
            if (! $this->replacedEntry->entry($ro, $storability)) {
                return false;
            }

            return $storesView ? $this->storage->saveView($ro, $ttl) : $this->storage->saveValue($ro, $ttl);
        } finally {
            // The response keeps the rendering's headers (Content-Type); a value entry does not store them
            $ro->headers = array_replace($ro->headers, $ofRendering);
        }
    }

    private function storability(ResourceObject $ro, CacheLifetime|null $lifetime): Storability
    {
        $storability = $this->declaredCacheControl->storability($ro);
        if ($storability === Storability::Shared && $lifetime?->isExpired() === true) {
            return Storability::Expired;
        }

        return $storability;
    }

    /**
     * Renders the miss response so the validator stands for the string the client receives.
     * The renderer's changes to headers and body are undone; a HAL renderer moves embedded requests out of the body.
     *
     * @return array<string, string> the headers the renderer set, for the caller to put back on the response
     */
    private function renderValue(ResourceObject $ro, HttpCache|null $httpCache): array
    {
        if ($ro->code !== 200 || ($httpCache instanceof HttpCache && $httpCache->etag)) {
            return []; // the validator, if any, does not stand for the view
        }

        $returned = [$ro->headers, $ro->body];
        $ro->view = null;
        try {
            $ro->view = $ro->toString();
            $ofRendering = array_diff_assoc($ro->headers, $returned[0]);
        } catch (Throwable) {
            $ro->view = null;
            $ofRendering = [];
        }

        [$ro->headers, $ro->body] = $returned;

        return $ofRendering;
    }

    private function clientCacheControl(CacheLifetime|null $lifetime): string|null
    {
        if ($lifetime === null) {
            return null;
        }

        return $lifetime->requiresRevalidation() ? 'max-age=0' : $this->headerSetter->maxAge($lifetime->ttl);
    }

    private function lifetime(ResourceObject $ro, Cacheable|null $cacheable): CacheLifetime|null
    {
        if ($cacheable === null) {
            return null;
        }

        $lifetime = CacheLifetime::from($ro, $cacheable, $this->expiry);
        $this->log->event(new CachePolicyContext(
            (string) $ro->uri,
            $lifetime->expiry,
            $lifetime->expirySecond,
            $lifetime->expiryAt,
            $lifetime->ttl,
        ));

        return $lifetime;
    }

    /** {@inheritDoc} */
    #[Override]
    public function get(AbstractUri $uri): ResourceState|null
    {
        $state = $this->storage->get($uri);

        if (! $state instanceof ResourceState) {
            return null;
        }

        $state->headers[Header::AGE] = (string) (time() - $state->storedAt);

        return $state;
    }

    /** {@inheritDoc} */
    #[Override]
    public function purge(AbstractUri $uri)
    {
        $tags = $this->cacheTags->forUri($uri)->toArray();

        return $this->log->manual(
            new ManualPurgeContext((string) $uri),
            ManualPurgeResultContext::class,
            fn (): bool => $this->storage->invalidateTags($tags),
            new PurgeContext((string) $uri),
        );
    }

    private function getCacheableAnnotation(ResourceObject $ro): Cacheable|null
    {
        $attributes = (new ReflectionClass($ro))->getAttributes(Cacheable::class);

        return isset($attributes[0]) ? $attributes[0]->newInstance() : null;
    }
}
