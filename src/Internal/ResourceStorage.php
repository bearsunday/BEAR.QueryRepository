<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal;

use BEAR\QueryRepository\Exception\CacheStoreException;
use BEAR\QueryRepository\Header;
use BEAR\QueryRepository\Log\Context\InvalidateContext;
use BEAR\QueryRepository\Log\Context\ManualInvalidateContext;
use BEAR\QueryRepository\Log\Context\ManualInvalidateResultContext;
use BEAR\QueryRepository\Log\Context\SaveDonutContext;
use BEAR\QueryRepository\Log\Context\SaveDonutViewContext;
use BEAR\QueryRepository\Log\Context\SaveValueContext;
use BEAR\QueryRepository\Log\Context\SaveViewContext;
use BEAR\QueryRepository\NullPurger;
use BEAR\QueryRepository\PurgerInterface;
use BEAR\QueryRepository\ResourceDonut;
use BEAR\QueryRepository\ResourceState;
use BEAR\QueryRepository\ResourceStorageInterface;
use BEAR\RepositoryModule\Annotation\ResourceObjectPool;
use BEAR\Resource\AbstractUri;
use BEAR\Resource\ResourceObject;
use Koriym\SemanticLogger\NullSemanticLogger;
use Koriym\SemanticLogger\SemanticLoggerInterface;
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
 *     log?: CacheLogScope,
 *     logger?: SemanticLoggerInterface,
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
    private const string KEY_RO = 'ro-';

    private const string KEY_DONUT = 'donut-';

    /** Indexed by (int) no-CDN: [0] "purged", [1] "skipped" (NullPurger). */
    private const array CDN_OK_STATUS = ['purged', 'skipped'];

    /** @var ProviderInterface<TagAwareAdapterInterface> */
    private ProviderInterface $roPoolProvider;
    private TagAwareAdapterInterface $roPool;

    /** @param ProviderInterface<TagAwareAdapterInterface> $roPoolProvider */
    public function __construct(
        private CacheLogScope $log,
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

    /** {@inheritDoc} */
    #[Override]
    public function get(AbstractUri $uri): ResourceState|null
    {
        $state = $this->read($this->getUriKey($uri, self::KEY_RO));
        assert($state instanceof ResourceState || $state === null);

        return $state;
    }

    #[Override]
    public function getDonut(AbstractUri $uri): ResourceDonut|null
    {
        $donut = $this->read($this->getUriKey($uri, self::KEY_DONUT));
        assert($donut instanceof ResourceDonut || $donut === null);

        return $donut;
    }

    /** A validator is "K.H"; K and the request's vary values locate the entry. */
    #[Override]
    public function validatedEntry(string $ifNoneMatch, AbstractUri|null $uri = null): ResourceState|null
    {
        $locator = $uri === null ? null : $this->identityFactory->locator($uri);
        foreach (array_unique($this->entityTags->of($ifNoneMatch)) as $opaqueTag) {
            $entryLocator = $this->identityFactory->locatorOf($opaqueTag);
            if ($entryLocator === null || ($locator !== null && $entryLocator !== $locator)) {
                continue;
            }

            $state = $this->read($this->identityFactory->storageKey($entryLocator, self::KEY_RO));
            assert($state instanceof ResourceState || $state === null);
            if (in_array($state?->headers[Header::ETAG] ?? null, ['"' . $opaqueTag . '"', 'W/"' . $opaqueTag . '"'], true)) {
                return $state;
            }
        }

        return null;
    }

    /** {@inheritDoc} */
    #[Override]
    public function hasEtag(string $etag): bool
    {
        return $this->validatedEntry($etag) !== null;
    }

    /** {@inheritDoc} */
    #[Override]
    public function invalidateTags(array $tags): bool
    {
        return $this->log->manual(new ManualInvalidateContext($tags), ManualInvalidateResultContext::class, fn (): bool => $this->invalidate($tags));
    }

    /** @param list<string> $tags */
    private function invalidate(array $tags): bool
    {
        $start = hrtime(true);
        $roOk = $this->guard(fn (): bool => $this->roPool->invalidateTags($tags));

        $purgerError = null;
        try {
            ($this->purger)(implode(' ', $tags));
        } catch (Throwable $e) {
            $purgerError = $e;
        }

        $this->log->event(new InvalidateContext(
            $tags,
            roPoolInvalidated: $roOk,
            cdnStatus: $purgerError === null ? $this->getCdnOkStatus() : 'failed',
            durationMs: round((hrtime(true) - $start) / 1_000_000, 3),
        ));

        if ($purgerError !== null) {
            // Fail-closed: a command throws it after its other purges and reads; the automatic write inside a GET catches it and degrades.
            throw new CacheStoreException($purgerError->getMessage(), 0, $purgerError);
        }

        return $roOk;
    }

    /** @return "purged"|"skipped" */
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

    /** {@inheritDoc} */
    #[Override]
    public function saveDonut(AbstractUri $uri, ResourceDonut $donut, int|null $ttl, array $headerKeys): bool
    {
        $ttl = $this->nonNegative($ttl);
        $key = $this->getUriKey($uri, self::KEY_DONUT);
        $headerKeys = $this->cacheTags->ofEntry(new TagSet($headerKeys))->toArray();
        $saved = $this->saveToPool($key, $donut, $headerKeys, $ttl);
        // saved=false is logged, not asserted, so a store failure stays observable.
        $this->log->event(new SaveDonutContext((string) $uri, $headerKeys, $ttl, $saved));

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
        $locator = $this->identityFactory->locator($ro->uri);
        $this->locateEtag($ro, $locator);
        $resourceState = ResourceState::create($ro, $body, $view);
        $key = $this->identityFactory->storageKey($locator, self::KEY_RO);
        // An ETag is content-versioned; as a tag it would leave Sets nothing invalidates.
        $tags = $this->cacheTags->ofEntry($this->cacheTags->tags($ro, $tags === null ? null : new TagSet($tags)))->toArray();
        $saved = $this->saveToPool($key, $resourceState, $tags, $ttl);
        $this->log->event(new $contextClass((string) $ro->uri, $tags, $ttl, $saved));

        return $saved;
    }

    /** Prefix the validator with the K of the entry that will hold it. */
    private function locateEtag(ResourceObject $ro, string $locator): void
    {
        if (! isset($ro->headers[Header::ETAG])) {
            return;
        }

        $etag = $ro->headers[Header::ETAG];
        $weak = str_starts_with($etag, 'W/') ? 'W/' : '';
        $opaque = trim(substr($etag, strlen($weak)), '"');
        $prefix = $locator . '.';
        $located = str_starts_with($opaque, $prefix) ? $opaque : $prefix . $opaque;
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

    /** Skip cleanup on TagAwareAdapter: it verifies tag versions on read. Native adapters can leave an untagged entry after a failed save. */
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

    private function read(string $key): mixed
    {
        return $this->guard(fn () => $this->roPool->getItem($key))->get();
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
     * Wraps store failures as CacheStoreException so interceptors can catch narrowly.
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
            throw new CacheStoreException($e->getMessage(), 0, $e);
        }
    }

    /** @return Props */
    public function __serialize(): array
    {
        return [
            'log' => $this->log,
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
        $this->log = $data['log'] ?? new CacheLogScope($data['logger'] ?? new NullSemanticLogger());
        $this->purger = $data['purger'];
        $this->identityFactory = $data['identityFactory'];
        $this->cacheTags = $data['cacheTags'];
        $this->evaluateBody = $data['evaluateBody'];
        $this->entityTags = $data['entityTags'];
        $this->initializePool($data['roProvider']);
    }
}
