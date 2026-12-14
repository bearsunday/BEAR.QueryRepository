<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal;

use BEAR\QueryRepository\DonutRendererInterface;
use BEAR\QueryRepository\DonutRepositoryInterface;
use BEAR\QueryRepository\Log\Context\CacheHitContext;
use BEAR\QueryRepository\Log\Context\CacheMissContext;
use BEAR\QueryRepository\Log\Context\CdnHeadersContext;
use BEAR\QueryRepository\Log\Context\ManualStoreContext;
use BEAR\QueryRepository\Log\Context\ManualStoreResultContext;
use BEAR\QueryRepository\Log\Context\PutDonutContext;
use BEAR\QueryRepository\Log\Context\PutSkippedContext;
use BEAR\QueryRepository\Log\Context\RefreshDonutContext;
use BEAR\QueryRepository\Log\Context\SaveDonutContext;
use BEAR\QueryRepository\QueryRepositoryInterface;
use BEAR\QueryRepository\ResourceDonut;
use BEAR\QueryRepository\ResourceState;
use BEAR\QueryRepository\ResourceStorageInterface;
use BEAR\Resource\ResourceInterface;
use BEAR\Resource\ResourceObject;
use Override;
use Ray\Di\Di\Set;
use Ray\Di\ProviderInterface;
use Throwable;

use function explode;
use function max;

/** @internal */
final readonly class DonutRepository implements DonutRepositoryInterface
{
    /**
     * @param ProviderInterface<DonutRendererInterface> $rendererProvider
     *
     * @SuppressWarnings("PHPMD.ExcessiveParameterList")
     */
    public function __construct(
        private QueryRepositoryInterface $queryRepository,
        private HeaderSetter $headerSetter,
        private ResourceStorageInterface $resourceStorage,
        private ResourceInterface $resource,
        private CacheLogScope $log,
        #[Set(DonutRendererInterface::class)]
        private ProviderInterface $rendererProvider,
        private DeclaredCacheControl $declaredCacheControl,
        private ReplacedEntry $replacedEntry,
        private CacheTags $cacheTags,
        private CacheDependencyCollector $dependencyCollector,
    ) {
    }

    #[Override]
    public function get(ResourceObject $ro): ResourceObject|null
    {
        // A failed read restores the resource as it came in
        $incoming = [$ro->body, $ro->headers, $ro->code, $ro->view];
        try {
            $maybeState = $this->queryRepository->get($ro->uri);
            if ($maybeState instanceof ResourceState) {
                // Not visit(): the stored view's empty body and unserialized uri would clobber the live ones
                $ro->code = $maybeState->code;
                $ro->headers = $maybeState->headers;
                $ro->view = $maybeState->view;

                return $ro;
            }

            return $this->refreshDonut($ro);
        } catch (Throwable $e) {
            [$ro->body, $ro->headers, $ro->code, $ro->view] = $incoming;

            throw $e;
        }
    }

    /** {@inheritDoc} */
    #[Override]
    public function putStatic(ResourceObject $ro, int|null $ttl = null, int|null $sMaxAge = null): ResourceObject
    {
        return $this->store($ro, true, $this->lifetime($ttl), $this->lifetime($sMaxAge));
    }

    /** {@inheritDoc} */
    #[Override]
    public function putDonut(ResourceObject $ro, int|null $donutTtl): ResourceObject
    {
        return $this->store($ro, false, $this->lifetime($donutTtl), null);
    }

    private function lifetime(int|null $seconds): int|null
    {
        return $seconds === null ? null : max(0, $seconds);
    }

    private function store(ResourceObject $ro, bool $isPage, int|null $ttl, int|null $sMaxAge): ResourceObject
    {
        $this->log->manual(new ManualStoreContext((string) $ro->uri), ManualStoreResultContext::class, fn (): bool => $this->write($ro, $isPage, $ttl, $sMaxAge));

        return $ro;
    }

    private function write(ResourceObject $ro, bool $isPage, int|null $ttl, int|null $sMaxAge): bool
    {
        $keys = $this->dependencyCollector->begin($this->cacheTags->own($ro));

        return $this->dependencyCollector->materials($ro, $keys, fn (): bool => $this->save($ro, $keys, $isPage, $ttl, $sMaxAge));
    }

    private function save(ResourceObject $ro, Dependencies $keys, bool $isPage, int|null $ttl, int|null $sMaxAge): bool
    {
        $this->log->event(new PutDonutContext((string) $ro->uri, $ttl, $sMaxAge));
        $templateTags = $this->cacheTags->tags($ro)->toArray();
        // A renderer per write isolates hole views across requests and coroutines
        $renderer = $this->rendererProvider->get();
        $donut = ResourceDonut::create($ro, $renderer, $keys, $sMaxAge, $isPage)->withStorageState($ttl, $templateTags);
        $notRead = $keys->firstNotRead();
        if ($notRead !== null) {
            $this->dependencyCollector->forbidSharing($ro, $notRead);
        }

        $storability = $this->declaredCacheControl->storability($ro);
        $keys->addTo($ro);
        $this->cacheTags->tagHeader($ro);
        // Akamai renames Surrogate-Key to Edge-Cache-Tag, so read the tags first
        $viewTags = null;
        if ($isPage) {
            $viewTags = $this->headerSetter->page($ro, $storability, $sMaxAge, $this->declaredCacheControl->cacheControl($ro), null);
        } else {
            $this->headerSetter->template($ro, $storability);
        }

        $this->logCdnHeaders($ro);
        if (! $this->replacedEntry->page($ro, $storability)) {
            return false;
        }

        $viewSaved = true;
        if ($viewTags !== null) {
            $viewSaved = $this->resourceStorage->saveDonutView($ro, $sMaxAge, $viewTags->toArray());
            $donut = $donut->withContentState($ro);
        }

        $donutSaved = $this->resourceStorage->saveDonut($ro->uri, $donut, $ttl, $templateTags);

        return $viewSaved && $donutSaved;
    }

    /** {@inheritDoc} */
    #[Override]
    public function invalidateTags(array $tags): void
    {
        $this->resourceStorage->invalidateTags($tags);
    }

    private function refreshDonut(ResourceObject $ro): ResourceObject|null
    {
        $donut = $this->resourceStorage->getDonut($ro->uri);
        if (! $donut instanceof ResourceDonut) {
            $this->log->event(new CacheMissContext('donut'));

            return null;
        }

        $this->log->event(new CacheHitContext('donut'));
        $this->log->event(new RefreshDonutContext((string) $ro->uri));
        $dependencies = $this->dependencyCollector->begin(new TagSet());
        $donut->refresh($this->resource, $ro, $dependencies);
        $this->cacheTags->tagHeader($ro);
        $notRead = $dependencies->firstNotRead();
        if ($notRead !== null) {
            $this->dependencyCollector->forbidSharing($ro, $notRead);
            $this->headerSetter->template($ro, Storability::Unstorable);
            $this->logCdnHeaders($ro);
            $this->log->event(new PutSkippedContext((string) $ro->uri, 'unstorable'));

            return $ro;
        }

        if (! $donut->isPage) {
            $this->logCdnHeaders($ro);
            $this->log->event(new PutSkippedContext((string) $ro->uri, 'not-cacheable'));

            return $ro;
        }

        // Byte-identical recomposed content keeps the original Last-Modified
        $lastModified = $donut->getUnchangedLastModified((string) $ro->view);
        $surrogateKeys = $this->headerSetter->page($ro, Storability::Shared, $donut->sMaxAge, $this->declaredCacheControl->cacheControl($ro), $lastModified);
        $this->logCdnHeaders($ro);
        if ($lastModified === null) {
            $this->recordContentState($ro, $donut);
        }

        $this->resourceStorage->saveDonutView($ro, $donut->sMaxAge, $surrogateKeys->toArray());

        return $ro;
    }

    private function logCdnHeaders(ResourceObject $ro): void
    {
        $headers = [];
        foreach (HeaderSetter::CDN_FACING_HEADERS as $name) {
            if (isset($ro->headers[$name])) {
                $headers[$name] = $ro->headers[$name];
            }
        }

        $surrogateKeys = [];
        foreach (HeaderSetter::CDN_KEY_HEADERS as $name) {
            if (isset($ro->headers[$name])) {
                $surrogateKeys = [...$surrogateKeys, ...explode(' ', $ro->headers[$name])];
            }
        }

        $this->log->event(new CdnHeadersContext((string) $ro->uri, $headers, $surrogateKeys));
    }

    /** The state rides on the template's remaining TTL; at 0 the write is skipped */
    private function recordContentState(ResourceObject $ro, ResourceDonut $donut): void
    {
        $remainingTtl = $donut->getRemainingStorageTtl();
        $storageTags = $donut->getStorageTags();
        if ($remainingTtl === 0) {
            $this->log->event(new SaveDonutContext((string) $ro->uri, $storageTags, 0, false));

            return;
        }

        $this->resourceStorage->saveDonut($ro->uri, $donut->withContentState($ro), $remainingTtl, $storageTags);
    }
}
