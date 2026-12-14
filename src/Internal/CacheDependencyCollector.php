<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal;

use BEAR\QueryRepository\CacheDependencyInterface;
use BEAR\QueryRepository\Header;
use BEAR\QueryRepository\Log\Context\DependencyNotReadContext;
use BEAR\QueryRepository\Log\Context\DependencySkippedContext;
use BEAR\RepositoryModule\Annotation\CacheLog;
use BEAR\Resource\AbstractRequest;
use BEAR\Resource\Request;
use BEAR\Resource\ResourceObject;
use Closure;
use Koriym\SemanticLogger\SemanticLoggerInterface;

/** @internal */
final readonly class CacheDependencyCollector
{
    public function __construct(
        private DependsOnTags $dependsOnTags,
        private ResourceParamSources $resourceParamSources,
        private CacheDependencyInterface $cacheDependency,
        private CacheTags $cacheTags,
        private CacheIdentityFactory $identityFactory,
        #[CacheLog]
        private SemanticLoggerInterface $logger,
    ) {
    }

    /** @param TagSet $keys the keys the response has before anything is collected */
    public function begin(TagSet $keys): Dependencies
    {
        return new Dependencies($keys, $this->dependsOnTags, $this->resourceParamSources, $this->cacheTags, $this->identityFactory);
    }

    /** Materializes each child first: __toString() memoizes the run, __invoke() would execute the child again */
    public function collect(ResourceObject $ro): void
    {
        try {
            $this->dependsOnTags->storing($ro, function () use ($ro): void {
                $dependencies = $this->begin(new TagSet());
                $this->declared($ro);
                foreach (EmbeddedRequests::of($ro) as $request) {
                    $this->materialize($request);
                    $child = $request->resourceObject;
                    $this->depends($ro, $child, $dependencies->read($child));
                }
            });
        } catch (DependencyNotRead $e) {
            $this->forbidSharing($ro, $e);
        }
    }

    /**
     * @param Closure(): T $write runs while $ro is still being stored: the donut it creates runs the children
     *
     * @return T
     *
     * @template T
     */
    public function materials(ResourceObject $ro, Dependencies $dependencies, Closure $write): mixed
    {
        return $this->dependsOnTags->storing($ro, function () use ($ro, $dependencies, $write): mixed {
            try {
                $this->declared($ro);
                foreach (EmbeddedRequests::of($ro) as $request) {
                    $child = $request->resourceObject;
                    $this->depends($ro, $child, $dependencies->embedded($child));
                }
            } catch (DependencyNotRead $e) {
                $this->forbidSharing($ro, $e);
            }

            return $write();
        });
    }

    /** A response that would miss a purge is stored neither here nor by a CDN */
    public function forbidSharing(ResourceObject $ro, DependencyNotRead $notRead): void
    {
        $ro->headers[Header::keyOf($ro->headers, Header::CACHE_CONTROL)] = 'no-store';
        $this->logger->event(new DependencyNotReadContext((string) $ro->uri, $notRead->uri, $notRead->reason));
    }

    /** A #[ResourceParam] resource is gone by now, so the dependency is built from its URI */
    private function declared(ResourceObject $ro): void
    {
        $this->dependsOnTags->declared($ro)?->addTo($ro);
        foreach (($this->resourceParamSources)($ro) as $source) {
            $this->cacheDependency->depends($ro, $source);
        }
    }

    private function depends(ResourceObject $ro, ResourceObject $child, bool $depends): void
    {
        if (! $depends) {
            $this->logger->event(DependencySkippedContext::of($ro, $child));

            return;
        }

        $this->cacheDependency->depends($ro, $child);
    }

    /** Runs the child once and renders it, then gives back the body it returned: a HAL renderer moves embedded requests out of it */
    private function materialize(AbstractRequest $request): void
    {
        /** @psalm-suppress MixedAssignment */
        $child = $request instanceof Request ? $request->jsonSerialize() : null;
        /** @psalm-suppress MixedAssignment */
        $returned = $child instanceof ResourceObject ? $child->body : null;
        (string) $request;
        if ($child instanceof ResourceObject) {
            $child->body = $returned;
        }
    }
}
