<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Interceptor;

use BEAR\QueryRepository\DonutRepositoryInterface;
use BEAR\QueryRepository\Header;
use BEAR\QueryRepository\Internal\CacheFailure;
use BEAR\QueryRepository\Internal\CacheLogScope;
use BEAR\QueryRepository\Log\Context\GetContext;
use BEAR\QueryRepository\Log\Context\PutSkippedContext;
use BEAR\Resource\Code;
use BEAR\Resource\ResourceObject;
use Override;
use Ray\Aop\MethodInterceptor;
use Ray\Aop\MethodInvocation;
use Throwable;

use function assert;

/** @internal */
abstract class AbstractDonutCacheInterceptor implements MethodInterceptor
{
    public function __construct(
        private readonly DonutRepositoryInterface $donutRepository,
        private readonly CacheFailure $failure,
        private readonly CacheLogScope $log,
    ) {
    }

    #[Override]
    final public function invoke(MethodInvocation $invocation)
    {
        $ro = $invocation->getThis();
        assert($ro instanceof ResourceObject);

        return $this->log->read(new GetContext((string) $ro->uri), 'donut-view', function () use ($invocation, $ro): array {
            $cached = $this->fromCache($ro);

            return [$cached ?? $this->render($invocation), $cached !== null];
        });
    }

    /** @param MethodInvocation<object> $invocation */
    private function render(MethodInvocation $invocation): ResourceObject
    {
        /** @var ResourceObject $fresh */
        $fresh = $invocation->proceed();

        return $this->handleProceedResult($fresh);
    }

    private function fromCache(ResourceObject $ro): ResourceObject|null
    {
        try {
            return $this->donutRepository->get($ro);
        } catch (Throwable $e) {
            $this->failure->degrade((string) $ro->uri, 'read', $e);

            return null;
        }
    }

    private function handleProceedResult(ResourceObject $ro): ResourceObject
    {
        if (isset($ro->headers[Header::ETAG])) {
            $this->log->event(new PutSkippedContext((string) $ro->uri, 'etag-present'));

            return $ro;
        }

        if ($ro->code >= Code::BAD_REQUEST) {
            $this->log->event(new PutSkippedContext((string) $ro->uri, 'error-code', $ro->code));

            return $ro;
        }

        return $this->putRecorded($ro);
    }

    private function putRecorded(ResourceObject $ro): ResourceObject
    {
        try {
            return $this->put($this->donutRepository, $ro);
        } catch (Throwable $e) {
            $this->failure->degrade((string) $ro->uri, 'write', $e);

            return $ro;
        }
    }

    abstract protected function put(DonutRepositoryInterface $donutRepository, ResourceObject $ro): ResourceObject;
}
