<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal;

use BEAR\QueryRepository\Exception\AppSurrogateKeyNotBound;
use BEAR\QueryRepository\Exception\CacheStoreException;
use BEAR\QueryRepository\ResourceStorageInterface;
use BEAR\RepositoryModule\Annotation\AppSurrogateKey;
use BEAR\RepositoryModule\Annotation\PurgeAll;
use Ray\Aop\MethodInvocation;

/** @internal */
final readonly class PurgeAllCommand
{
    /** @param string|null $appKey null unless AppSurrogateKeyModule binds one */
    public function __construct(
        private ResourceStorageInterface $storage,
        #[AppSurrogateKey]
        private string|null $appKey = null,
    ) {
    }

    /**
     * Called before the write runs
     *
     * @param MethodInvocation<object> $invocation
     *
     * @throws AppSurrogateKeyNotBound
     */
    public function validate(MethodInvocation $invocation): void
    {
        if ($this->appKey === null && $this->isDeclared($invocation)) {
            $method = $invocation->getMethod();

            throw new AppSurrogateKeyNotBound($method->getDeclaringClass()->getName() . '::' . $method->getName());
        }
    }

    /**
     * @param MethodInvocation<object> $invocation
     *
     * @throws CacheStoreException
     */
    public function __invoke(MethodInvocation $invocation): void
    {
        if ($this->appKey !== null && $this->isDeclared($invocation)) {
            $this->storage->invalidateTags([$this->appKey]);
        }
    }

    /** @param MethodInvocation<object> $invocation */
    private function isDeclared(MethodInvocation $invocation): bool
    {
        return $invocation->getMethod()->getAnnotation(PurgeAll::class) !== null;
    }
}
