<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal;

use BEAR\QueryRepository\Exception\ExpireAtKeyNotExists;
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
use function is_array;
use function max;
use function serialize;
use function sprintf;
use function strtotime;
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
        $storesView = $cacheable instanceof Cacheable && $cacheable->type === 'view';
        if ($storesView) {
            // The view is the entry, so a failed rendering fails the write
            $ro->toString();
        }

        $policy = $cacheable instanceof Cacheable ? $this->cachePolicy($ro, $cacheable) : null;
        $ttl = $policy->resolvedTtl ?? 0;
        $storability = $this->storability($ro, $policy);
        if ($storability === Storability::Shared) {
            // Serialize first: a refusal must surface before the cleanup purges the entry and its dependents
            serialize(($this->evaluateBody)($ro->body));
        }

        $ofRendering = $storesView || $storability !== Storability::Shared ? [] : $this->renderValue($ro, $httpCache);
        try {
            $this->headerSetter->entry($ro, $storability, $this->clientCacheControl($policy), $httpCache);
            if (! $this->replacedEntry->entry($ro, $storability)) {
                return false;
            }

            return $storesView ? $this->storage->saveView($ro, $ttl) : $this->storage->saveValue($ro, $ttl);
        } finally {
            // The response keeps the rendering's headers (Content-Type); a value entry does not store them
            $ro->headers = array_replace($ro->headers, $ofRendering);
        }
    }

    private function storability(ResourceObject $ro, CachePolicyContext|null $policy): Storability
    {
        $storability = $this->declaredCacheControl->storability($ro);
        if ($policy === null || $storability !== Storability::Shared) {
            return $storability;
        }

        return $policy->expiryAt !== null && $policy->resolvedTtl === 0 ? Storability::Expired : Storability::Shared;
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

    private function clientCacheControl(CachePolicyContext|null $policy): string|null
    {
        return $policy?->expiry === 'never' ? 'max-age=0' : $this->headerSetter->maxAge($policy->resolvedTtl ?? 0);
    }

    private function cachePolicy(ResourceObject $ro, Cacheable $cacheable): CachePolicyContext
    {
        [$expiry, $expirySecond, $expiryAt, $seconds] = match (true) {
            $cacheable->expiryAt !== '' => [null, null, $cacheable->expiryAt, $this->getExpiryAtSec($ro, $cacheable)],
            $cacheable->expirySecond !== 0 => [null, $cacheable->expirySecond, null, $cacheable->expirySecond],
            default => [$cacheable->expiry, null, null, $this->expiry->getTime($cacheable->expiry)],
        };
        $policy = new CachePolicyContext((string) $ro->uri, $expiry, $expirySecond, $expiryAt, max(0, $seconds));
        $this->log->event($policy);

        return $policy;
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

    private function getExpiryAtSec(ResourceObject $ro, Cacheable $cacheable): int
    {
        if (! is_array($ro->body) || ! isset($ro->body[$cacheable->expiryAt])) {
            $msg = sprintf('%s::%s', $ro::class, $cacheable->expiryAt);

            throw new ExpireAtKeyNotExists($msg);
        }

        /** @var string $expiryAt */
        $expiryAt = $ro->body[$cacheable->expiryAt];

        return (int) strtotime($expiryAt) - time();
    }
}
