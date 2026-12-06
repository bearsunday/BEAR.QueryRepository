<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Interceptor;

use BEAR\QueryRepository\Internal\CacheFailure;
use BEAR\QueryRepository\Internal\CacheLogScope;
use BEAR\QueryRepository\Log\Context\GetContext;
use BEAR\QueryRepository\Log\Context\PurgeContext;
use BEAR\QueryRepository\Log\Context\PutSkippedContext;
use BEAR\QueryRepository\QueryRepositoryInterface;
use BEAR\QueryRepository\ResourceState;
use BEAR\QueryRepository\ResourceStorageInterface;
use BEAR\QueryRepository\UriTagInterface;
use BEAR\Resource\ResourceObject;
use Override;
use Ray\Aop\MethodInterceptor;
use Ray\Aop\MethodInvocation;
use Throwable;

use function assert;

/**
 * Interceptor for TTL-based caching of #[Cacheable] onGet()
 *
 * @see \BEAR\RepositoryModule\Annotation\Cacheable
 * @internal
 */
final readonly class CacheInterceptor implements MethodInterceptor
{
    public function __construct(
        private QueryRepositoryInterface $repository,
        private CacheFailure $failure,
        private ResourceStorageInterface $storage,
        private UriTagInterface $uriTag,
        private CacheLogScope $log,
    ) {
    }

    #[Override]
    public function invoke(MethodInvocation $invocation)
    {
        $ro = $invocation->getThis();
        assert($ro instanceof ResourceObject);

        return $this->log->read(new GetContext((string) $ro->uri), 'resource', fn (): array => $this->answer($invocation, $ro));
    }

    /**
     * @param MethodInvocation<object> $invocation
     *
     * @return array{ResourceObject, bool} the response, and whether the store answered it
     */
    private function answer(MethodInvocation $invocation, ResourceObject $ro): array
    {
        try {
            $state = $this->repository->get($ro->uri);
        } catch (Throwable $e) {
            $this->failure->degrade((string) $ro->uri, 'read', $e);

            /** @var ResourceObject $unstored */
            $unstored = $invocation->proceed();

            return [$unstored, false];
        }

        if ($state instanceof ResourceState) {
            $state->visit($ro);

            return [$ro, true];
        }

        return [$this->store($invocation), false];
    }

    /** @param MethodInvocation<object> $invocation */
    private function store(MethodInvocation $invocation): ResourceObject
    {
        /** @psalm-suppress MixedAssignment */
        $ro = $invocation->proceed();
        assert($ro instanceof ResourceObject);
        try {
            if ($ro->code !== 200) {
                // Record the actual non-200 code so the purge below can tell them apart.
                $this->log->event(new PutSkippedContext((string) $ro->uri, 'error-code', $ro->code));
                // Only this URI's own tag: purge() would also evict its query variants.
                $this->log->event(new PurgeContext((string) $ro->uri));
                $this->storage->invalidateTags([($this->uriTag)($ro->uri)]);

                return $ro;
            }

            $this->repository->put($ro);
        } catch (Throwable $e) {
            $this->failure->degrade((string) $ro->uri, 'write', $e);
        }

        return $ro;
    }
}
