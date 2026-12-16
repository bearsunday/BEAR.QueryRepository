<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Interceptor;

use BEAR\QueryRepository\Exception\CacheStoreException;
use BEAR\QueryRepository\Exception\ReturnValueIsNotResourceObjectException;
use BEAR\QueryRepository\Exception\UnmatchedQuery;
use BEAR\QueryRepository\Internal\CacheableClassMatcher;
use BEAR\QueryRepository\Internal\CommandQuery;
use BEAR\QueryRepository\Internal\CommandScope;
use BEAR\QueryRepository\Internal\MatchQuery;
use BEAR\QueryRepository\Internal\PurgeAllCommand;
use BEAR\QueryRepository\Internal\RefreshAnnotatedCommand;
use BEAR\QueryRepository\Internal\RefreshTemplateValidator;
use BEAR\QueryRepository\QueryRepositoryInterface;
use BEAR\RepositoryModule\Annotation\CacheableResponse;
use BEAR\RepositoryModule\Annotation\RefreshCache;
use BEAR\Resource\AbstractUri;
use BEAR\Resource\FactoryInterface;
use BEAR\Resource\InvokerInterface;
use BEAR\Resource\Request;
use BEAR\Resource\ResourceObject;
use Override;
use Ray\Aop\MethodInterceptor;
use Ray\Aop\MethodInvocation;
use ReflectionClass;

use function method_exists;

/**
 * After a write below 400: purges its own key, #[Purge]/#[Refresh]/#[Link(rel: 'collection')] URIs, and the application key for #[PurgeAll],
 * then reads again its own URI and each #[Refresh] URI. The first CacheStoreException is thrown after every read has run.
 *
 * @see https://bearsunday.github.io/manuals/1.0/en/cache.html#tag-based-cache-invalidation
 * @internal
 */
final readonly class CommandInterceptor implements MethodInterceptor
{
    public function __construct(
        private RefreshAnnotatedCommand $command,
        private CommandQuery $commandQuery,
        private MatchQuery $matchQuery,
        private QueryRepositoryInterface $repository,
        private FactoryInterface $factory,
        private InvokerInterface $invoker,
        private RefreshTemplateValidator $refreshTemplateValidator,
        private CommandScope $scope,
        private CacheableClassMatcher $cacheableClass,
        private PurgeAllCommand $purgeAll,
    ) {
    }

    #[Override]
    public function invoke(MethodInvocation $invocation): ResourceObject
    {
        ($this->refreshTemplateValidator)($invocation);
        $this->purgeAll->validate($invocation);
        $target = $invocation->getThis();
        $sent = $target instanceof ResourceObject ? $this->sent($target) : null;
        /** @psalm-suppress MixedAssignment */
        $ro = $invocation->proceed();
        if (! $ro instanceof ResourceObject) {
            throw new ReturnValueIsNotResourceObjectException($invocation->getThis()::class);
        }

        $this->scope->run($invocation, $ro, function () use ($invocation, $ro, $sent): void {
            $this->purgeAndRefresh($invocation, $ro, $sent);
        });

        return $ro;
    }

    /** @param MethodInvocation<object> $invocation */
    private function purgeAndRefresh(MethodInvocation $invocation, ResourceObject $ro, ResourceObject|null $sent): void
    {
        $stored = $this->isStored($invocation);
        $getQuery = $sent === null ? null : $this->getQuery($invocation, $sent, $stored);
        $targets = $this->command->declared($invocation, $ro);
        $own = $sent === null || $getQuery === null ? [] : $this->commandQuery->ownUris($sent, $getQuery);
        $failure = $this->purge([...$own, ...$targets->purge]);
        try {
            ($this->purgeAll)($invocation);
        } catch (CacheStoreException $e) {
            $failure ??= $e;
        }

        if ($stored && $sent !== null && $getQuery !== null) {
            $this->rebuild($invocation, $sent, $getQuery);
        }

        $this->command->refresh($targets->refresh);

        if ($targets->notExpandable !== null) {
            throw $targets->notExpandable;
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    /** The resource the write was sent to, cloned before the handler runs; null without a URI or onGet() */
    private function sent(ResourceObject $target): ResourceObject|null
    {
        /** @var AbstractUri|null $uri a resource object taken from the injector has none */
        $uri = $target->uri;

        return $uri === null || ! method_exists($target, 'onGet') ? null : clone $target;
    }

    /** @param MethodInvocation<object> $invocation */
    private function isStored(MethodInvocation $invocation): bool
    {
        $method = $invocation->getMethod();

        return $this->cacheableClass->matchesClass(new ReflectionClass($invocation->getThis()), [])
            || $method->getAnnotation(CacheableResponse::class) !== null
            || $method->getAnnotation(RefreshCache::class) !== null;
    }

    /**
     * @param MethodInvocation<object> $invocation
     *
     * @return array<string, mixed>|null
     */
    private function getQuery(MethodInvocation $invocation, ResourceObject $sent, bool $stored): array|null
    {
        try {
            return ($this->matchQuery)($sent);
        } catch (UnmatchedQuery $e) {
            $this->scope->skipUnmatched($invocation, $sent, $e, $stored);

            return null;
        }
    }

    /**
     * @param MethodInvocation<object> $invocation
     * @param array<string, mixed>     $getQuery
     */
    private function rebuild(MethodInvocation $invocation, ResourceObject $sent, array $getQuery): void
    {
        try {
            $get = $this->factory->newInstance($this->commandQuery->withoutQuery($sent));
            (new Request($this->invoker, $get))($getQuery);
        } catch (UnmatchedQuery $e) {
            $this->scope->skipUnmatched($invocation, $sent, $e, true);
        }
    }

    /**
     * Purges each URI once, compared by string
     *
     * @param list<AbstractUri> $uris
     *
     * @return CacheStoreException|null the first failure, such as a CDN purge that failed after the local pool was invalidated
     */
    private function purge(array $uris): CacheStoreException|null
    {
        $purged = [];
        $failure = null;
        foreach ($uris as $uri) {
            $key = (string) $uri;
            if (isset($purged[$key])) {
                continue;
            }

            $purged[$key] = true;
            try {
                $this->repository->purge($uri);
            } catch (CacheStoreException $e) {
                $failure ??= $e;
            }
        }

        return $failure;
    }
}
