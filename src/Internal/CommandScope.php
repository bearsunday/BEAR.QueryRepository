<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal;

use BEAR\QueryRepository\Exception\UnmatchedQuery;
use BEAR\QueryRepository\Log\Context\CacheErrorContext;
use BEAR\QueryRepository\Log\Context\CommandContext;
use BEAR\QueryRepository\Log\Context\CommandResultContext;
use BEAR\QueryRepository\Log\Context\PurgeSkippedContext;
use BEAR\RepositoryModule\Annotation\AbstractCommand;
use BEAR\RepositoryModule\Annotation\CacheLog;
use BEAR\RepositoryModule\Annotation\PurgeAll;
use BEAR\Resource\Code;
use BEAR\Resource\ResourceObject;
use Closure;
use Koriym\SemanticLogger\SemanticLoggerInterface;
use Ray\Aop\MethodInvocation;

use function intval;

/**
 * The logging scope of a write; its commands run only for a result below 400
 *
 * @internal
 */
final readonly class CommandScope
{
    public function __construct(
        #[CacheLog]
        private SemanticLoggerInterface $logger,
        private UnsafeMethodMatcher $unsafeMethod,
        private CommandQuery $commandQuery,
    ) {
    }

    /**
     * @param MethodInvocation<object> $invocation
     * @param Closure(): void          $commands
     */
    public function run(MethodInvocation $invocation, ResourceObject $ro, Closure $commands): void
    {
        $openId = $this->logger->open($this->context($invocation));
        try {
            if ($ro->code < Code::BAD_REQUEST) {
                $commands();
            }
        } finally {
            $this->logger->close(new CommandResultContext(intval($ro->code)), $openId);
        }
    }

    /**
     * A POST to a class that creates rather than addresses an entity is recorded and its own key skipped;
     * another method on a stored resource throws the mismatch.
     *
     * @param MethodInvocation<object> $invocation
     */
    public function skipUnmatched(MethodInvocation $invocation, ResourceObject $ro, UnmatchedQuery $e, bool $stored): void
    {
        if (! $stored) {
            $this->logger->event(new PurgeSkippedContext($this->commandQuery->withoutQuery($ro), PurgeSkippedContext::UNMATCHED_QUERY));

            return;
        }

        if (! $this->unsafeMethod->isPost($invocation->getMethod())) {
            throw $e;
        }

        $this->logger->event(new CacheErrorContext($this->commandQuery->withoutQuery($ro), 'write', $e->getMessage(), $e::class));
    }

    /** @param MethodInvocation<object> $invocation */
    private function context(MethodInvocation $invocation): CommandContext
    {
        $method = $invocation->getMethod();
        $annotations = [];
        foreach ($method->getAnnotations() as $annotation) {
            if ($annotation instanceof AbstractCommand) {
                $annotations[] = ['class' => $annotation::class, 'uri' => $annotation->uri];
                continue;
            }

            if ($annotation instanceof PurgeAll) {
                $annotations[] = ['class' => PurgeAll::class];
            }
        }

        return new CommandContext($method->getName(), $annotations);
    }
}
