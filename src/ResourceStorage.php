<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\QueryRepository\Exception\CacheStoreException;
use BEAR\QueryRepository\Log\Context\InvalidateContext;
use BEAR\QueryRepository\Log\Context\ManualInvalidateContext;
use BEAR\QueryRepository\Log\Context\ManualInvalidateResultContext;
use BEAR\QueryRepository\Log\Context\SaveDonutContext;
use BEAR\QueryRepository\Log\Context\SaveDonutViewContext;
use BEAR\QueryRepository\Log\Context\SaveValueContext;
use BEAR\QueryRepository\Log\Context\SaveViewContext;
use BEAR\RepositoryModule\Annotation\CacheLog;
use BEAR\RepositoryModule\Annotation\ResourceObjectPool;
use BEAR\Resource\AbstractUri;
use BEAR\Resource\ResourceObject;
use Koriym\SemanticLogger\SemanticLoggerInterface;
use Koriym\SemanticLogger\TopLevelAwareInterface;
use Override;
use Ray\Di\Di\Set;
use Ray\Di\ProviderInterface;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;
use Throwable;

use function array_unique;
use function assert;
use function hrtime;
use function implode;
use function in_array;
use function max;
use function round;
use function str_starts_with;
use function strlen;
use function substr;
use function trim;

/**
 * @psalm-type Props = array{
 *     logger: SemanticLoggerInterface,
 *     purger:PurgerInterface,
 *     roProvider:ProviderInterface<TagAwareAdapterInterface>,
 *     identityFactory: CacheIdentityFactory,
 *     cacheTags: CacheTags,
 *     evaluateBody: ResourceBodyEvaluator,
 *     entityTags: EntityTags,
 * }
 * @internal
 */
final class ResourceStorage implements ResourceStorageInterface
{
    /**
     * Resource object cache prefix
     */
    private const string KEY_RO = 'ro-';

    /**
     * Resource static cache prefix
     */
    private const string KEY_DONUT = 'donut-';

    /**
     * CDN status when the purge did not throw, indexed by (int) no-CDN:
     * [0] a configured purger ran -> "purged", [1] NullPurger -> "skipped"
     */
    private const array CDN_OK_STATUS = ['purged', 'skipped'];

    /** @var ProviderInterface<TagAwareAdapterInterface> */
    private ProviderInterface $roPoolProvider;
    private TagAwareAdapterInterface $roPool;

    /** @param ProviderInterface<TagAwareAdapterInterface> $roPoolProvider */
    public function __construct(
        #[CacheLog]
        private SemanticLoggerInterface $logger,
        private PurgerInterface $purger,
        private readonly CacheIdentityFactory $identityFactory,
        #[Set(TagAwareAdapterInterface::class, ResourceObjectPool::class)]
        ProviderInterface $roPoolProvider,
        private readonly CacheTags $cacheTags,
        private ResourceBodyEvaluator $evaluateBody,
        private EntityTags $entityTags,
    ) {
        $this->initializePool($roPoolProvider);
    }

    /** @param ProviderInterface<TagAwareAdapterInterface> $roPoolProvider */
    private function initializePool(ProviderInterface $roPoolProvider): void
    {
        $this->roPoolProvider = $roPoolProvider;
        $this->roPool = $roPoolProvider->get();
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function get(AbstractUri $uri): ResourceState|null
    {
        $item = $this->guard(fn () => $this->roPool->getItem($this->getUriKey($uri, self::KEY_RO)));
        $state = $item->get();
        assert($state instanceof ResourceState || $state === null);

        return $state;
    }

    #[Override]
    public function getDonut(AbstractUri $uri): ResourceDonut|null
    {
        $key = $this->getUriKey($uri, self::KEY_DONUT);
        $item = $this->guard(fn () => $this->roPool->getItem($key));
        $donut = $item->get();
        assert($donut instanceof ResourceDonut || $donut === null);

        return $donut;
    }

    /**
     * A validator is "K.H". K and the request's vary values name the entry, so one read decides,
     * and another variant's validator finds this request's entry, not its own.
     */
    #[Override]
    public function validatedEntry(string $ifNoneMatch, AbstractUri|null $uri = null): ResourceState|null
    {
        $locator = $uri === null ? null : $this->identityFactory->locator($uri);
        foreach (array_unique($this->entityTags->of($ifNoneMatch)) as $opaqueTag) {
            $entryLocator = $this->identityFactory->locatorOf($opaqueTag);
            if ($entryLocator === null || ($locator !== null && $entryLocator !== $locator)) {
                continue;
            }

            $key = $this->identityFactory->storageKey($entryLocator, self::KEY_RO);
            $state = $this->guard(fn () => $this->roPool->getItem($key))->get();
            assert($state instanceof ResourceState || $state === null);
            if (in_array($state?->headers[Header::ETAG] ?? null, ['"' . $opaqueTag . '"', 'W/"' . $opaqueTag . '"'], true)) {
                return $state;
            }
        }

        return null;
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function hasEtag(string $etag): bool
    {
        return $this->validatedEntry($etag) !== null;
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function invalidateTags(array $tags): bool
    {
        // A top-level call is a direct (non-AOP) one. Its manual_invalidate scope is open while the pool and
        // the CDN are invalidated, so what they log is read with the tags, and it closes when they throw.
        $isTopLevel = $this->logger instanceof TopLevelAwareInterface && $this->logger->isTopLevel();
        $openId = $isTopLevel ? $this->logger->open(new ManualInvalidateContext($tags)) : null;
        $invalidated = false;
        try {
            $start = hrtime(true);
            $roOk = $this->guard(fn (): bool => $this->roPool->invalidateTags($tags));

            // The outcome is logged before the failure is raised, and the local pool is invalidated
            // first, so a caller that retries does not double-invalidate.
            $purgerError = null;
            try {
                ($this->purger)(implode(' ', $tags));
            } catch (Throwable $e) {
                $purgerError = $e;
            }

            $this->logger->event(new InvalidateContext(
                $tags,
                roPoolInvalidated: $roOk,
                cdnStatus: $purgerError === null ? $this->getCdnOkStatus() : 'failed',
                durationMs: round((hrtime(true) - $start) / 1_000_000, 3),
            ));

            if ($purgerError !== null) {
                // Fail-closed, and typed like the rest of the cache path: a command throws it once its other purges
                // and reads have run, and a direct call has no catch, so it reaches the caller and the write is not
                // reported as done. The automatic write inside a GET does catch it, and degrades - that request
                // changed nothing, so nothing at the edge became stale by it.
                throw new CacheStoreException(previous: $purgerError);
            }

            return $invalidated = $roOk;
        } finally {
            if ($openId !== null) {
                $this->logger->close(new ManualInvalidateResultContext($invalidated), $openId);
            }
        }
    }

    /**
     * CDN status when the purge did not throw: "skipped" when no CDN is configured
     * (NullPurger), "purged" when a real purger ran — a branch-free lookup
     *
     * @return "purged"|"skipped"
     */
    private function getCdnOkStatus(): string
    {
        return self::CDN_OK_STATUS[(int) ($this->purger instanceof NullPurger)];
    }

    /**
     * {@inheritDoc}
     *
     * @return bool
     */
    #[Override]
    public function saveValue(ResourceObject $ro, int $ttl)
    {
        /** @psalm-suppress MixedAssignment $body */
        $body = ($this->evaluateBody)($ro->body);

        return $this->saveResourceState($ro, $body, null, $ttl, SaveValueContext::class);
    }

    /**
     * {@inheritDoc}
     *
     * @return bool
     */
    #[Override]
    public function saveView(ResourceObject $ro, int $ttl)
    {
        /** @psalm-suppress MixedAssignment $body */
        $body = ($this->evaluateBody)($ro->body);

        return $this->saveResourceState($ro, $body, $ro->view, $ttl, SaveViewContext::class);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function saveDonut(AbstractUri $uri, ResourceDonut $donut, int|null $ttl, array $headerKeys): bool
    {
        $ttl = $this->nonNegative($ttl);
        $key = $this->getUriKey($uri, self::KEY_DONUT);
        $headerKeys = $this->cacheTags->ofEntry(new TagSet($headerKeys))->toArray();
        $saved = $this->saveToPool($key, $donut, $headerKeys, $ttl);
        // saved=false is logged, not asserted: a quiet store failure must stay observable
        // in the log (an assert here would throw AFTER the event, contradicting it).
        $this->logger->event(new SaveDonutContext((string) $uri, $headerKeys, $ttl, $saved));

        return $saved;
    }

    #[Override]
    public function saveDonutView(ResourceObject $ro, int|null $ttl, array|null $tags = null): bool
    {
        return $this->saveResourceState($ro, [], $ro->view, $ttl, SaveDonutViewContext::class, $tags);
    }

    /**
     * @param class-string<SaveValueContext>|class-string<SaveViewContext>|class-string<SaveDonutViewContext> $contextClass
     * @param list<string>|null                                                                               $tags         null reads the Surrogate-Key header
     */
    private function saveResourceState(ResourceObject $ro, mixed $body, string|null $view, int|null $ttl, string $contextClass, array|null $tags = null): bool
    {
        $ttl = $this->nonNegative($ttl);
        $this->locateEtag($ro);
        $resourceState = ResourceState::create($ro, $body, $view);
        $key = $this->getUriKey($ro->uri, self::KEY_RO);
        // An ETag is never an invalidation tag: it is content-versioned, so each version
        // would leave a tag Set that nothing invalidates and a volatile-* eviction policy
        // never reclaims.
        $tags = $this->cacheTags->ofEntry($this->cacheTags->tags($ro, $tags === null ? null : new TagSet($tags)))->toArray();
        $saved = $this->saveToPool($key, $resourceState, $tags, $ttl);
        $this->logger->event(new $contextClass((string) $ro->uri, $tags, $ttl, $saved));

        return $saved;
    }

    /**
     * Prefix the validator with the K of the entry about to hold it, so a later If-None-Match
     * finds that entry by itself. Any EtagSetterInterface works: K is added here, not there.
     */
    private function locateEtag(ResourceObject $ro): void
    {
        if (! isset($ro->headers[Header::ETAG])) {
            return;
        }

        $etag = $ro->headers[Header::ETAG];
        $weak = str_starts_with($etag, 'W/') ? 'W/' : '';
        $opaque = trim(substr($etag, strlen($weak)), '"');
        $locator = $this->identityFactory->locator($ro->uri) . '.';
        $located = str_starts_with($opaque, $locator) ? $opaque : $locator . $opaque;
        $ro->headers[Header::ETAG] = $weak . '"' . $located . '"';
    }

    /** @param list<string> $tags */
    private function saveToPool(string $key, mixed $value, array $tags, int|null $ttl): bool
    {
        return $this->guard(function () use ($key, $value, $tags, $ttl): bool {
            $item = $this->roPool->getItem($key)->set($value)->tag($tags);
            if ($ttl !== null && $ttl > 0) {
                $item->expiresAfter($ttl);
            }

            try {
                if ($this->roPool->save($item)) {
                    return true;
                }
            } catch (Throwable $e) {
                $this->cleanupPartialSave($key);

                throw $e;
            }

            $this->cleanupPartialSave($key);

            return false;
        });
    }

    /**
     * Native tag-aware adapters (e.g. PdoTagAwareAdapter) write the item before its tag rows, so a
     * failed or throwing save can leave an untagged entry behind. TagAwareAdapter verifies tag versions
     * on read, so skipping cleanup avoids extra round trips when its backend is unreachable.
     */
    private function cleanupPartialSave(string $key): void
    {
        if ($this->roPool instanceof TagAwareAdapter) {
            return;
        }

        try {
            $this->roPool->deleteItem($key);
        } catch (Throwable) {
        }
    }

    private function nonNegative(int|null $ttl): int|null
    {
        return $ttl === null ? null : max(0, $ttl);
    }

    private function getUriKey(AbstractUri $uri, string $type): string
    {
        return $this->identityFactory->storageKey($this->identityFactory->locator($uri), $type);
    }

    /**
     * Run a store interaction, and let only its failure be the kind a cache path may swallow
     *
     * An interceptor degrades rather than failing a request whose response is already correct, but
     * `catch (Throwable)` there swallowed everything a write touches - a renderer with a bug, a
     * logic error introduced later. Wrapping here is what lets the catch be narrow: what the pool
     * raises arrives as CacheStoreException, and everything else keeps travelling.
     *
     * The CDN purge in invalidateTags() is raised by hand instead: its outcome is logged and the
     * local pool invalidated before it leaves, which a wrapper around the call cannot order.
     *
     * @param callable(): T $io
     *
     * @return T
     *
     * @template T
     */
    private function guard(callable $io): mixed
    {
        try {
            return $io();
        } catch (Throwable $e) {
            throw new CacheStoreException(previous: $e);
        }
    }

    public function __serialize(): array
    {
        return [
            'logger' => $this->logger,
            'purger' => $this->purger,
            'roProvider' => $this->roPoolProvider,
            'identityFactory' => $this->identityFactory,
            'cacheTags' => $this->cacheTags,
            'evaluateBody' => $this->evaluateBody,
            'entityTags' => $this->entityTags,
        ];
    }

    /**
     * @param Props $data
     *
     * @return void
     */
    public function __unserialize(array $data): void
    {
        $this->logger = $data['logger'];
        $this->purger = $data['purger'];
        $this->identityFactory = $data['identityFactory'];
        $this->cacheTags = $data['cacheTags'];
        $this->evaluateBody = $data['evaluateBody'];
        $this->entityTags = $data['entityTags'];
        $this->initializePool($data['roProvider']);
    }
}
