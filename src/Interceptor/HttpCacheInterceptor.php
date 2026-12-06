<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Interceptor;

use BEAR\QueryRepository\Header;
use BEAR\QueryRepository\Internal\DeclaredCacheControl;
use BEAR\RepositoryModule\Annotation\NoHttpCache;
use BEAR\Resource\ResourceObject;
use Override;
use Ray\Aop\MethodInterceptor;
use Ray\Aop\MethodInvocation;

use function assert;

/**
 * Sets Cache-Control for onGet of #[HttpCache] (200 responses) and #[NoHttpCache] (every response) classes
 *
 * @see \BEAR\RepositoryModule\Annotation\HttpCache
 * @see \BEAR\RepositoryModule\Annotation\NoHttpCache
 * @see https://bearsunday.github.io/manuals/1.0/en/cache.html
 * @internal
 */
final readonly class HttpCacheInterceptor implements MethodInterceptor
{
    public function __construct(
        private DeclaredCacheControl $declaredCacheControl,
    ) {
    }

    /** {@inheritDoc} */
    #[Override]
    public function invoke(MethodInvocation $invocation)
    {
        $target = $invocation->getThis();
        $cacheControl = $target instanceof ResourceObject ? $this->declaredCacheControl->attribute($target) : null;
        $ro = $invocation->proceed();
        assert($ro instanceof ResourceObject);
        if ($cacheControl !== null && ($ro->code === 200 || $cacheControl instanceof NoHttpCache)) {
            $ro->headers[Header::keyOf($ro->headers, Header::CACHE_CONTROL)] = (string) $cacheControl;
        }

        return $ro;
    }
}
