<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\QueryRepository\Log\Context\CacheHitContext;
use BEAR\QueryRepository\Log\Context\CacheMissContext;
use BEAR\QueryRepository\Log\Context\ManualInvalidateResultContext;
use BEAR\QueryRepository\Log\Context\ManualPurgeResultContext;
use BEAR\QueryRepository\Log\Context\ManualStoreResultContext;
use BEAR\QueryRepository\Log\TopLevelAwareInterface;
use BEAR\RepositoryModule\Annotation\CacheLog;
use Koriym\SemanticLogger\AbstractContext;
use Koriym\SemanticLogger\SemanticLoggerInterface;

use function hrtime;
use function round;

/**
 * The cache log as a class that opens scopes writes it
 *
 * @internal
 */
final readonly class CacheLogScope
{
    public function __construct(
        #[CacheLog]
        private SemanticLoggerInterface $logger,
    ) {
    }

    public function event(AbstractContext $context): void
    {
        $this->logger->event($context);
    }

    /**
     * The scope closes as a hit or a miss with the time the read took; a read that throws closes as a miss
     *
     * @param 'resource'|'donut-view'|'etag' $kind
     * @param callable(): array{T, bool}     $answer the answer, and whether the cache gave it
     *
     * @return T
     *
     * @template T
     */
    public function read(AbstractContext $open, string $kind, callable $answer): mixed
    {
        $openId = $this->logger->open($open);
        $start = hrtime(true);
        $hit = false;
        try {
            [$answered, $hit] = $answer();

            return $answered;
        } finally {
            $durationMs = round((hrtime(true) - $start) / 1_000_000, 3);
            $this->logger->close($hit ? new CacheHitContext($kind, $durationMs) : new CacheMissContext($kind, $durationMs), $openId);
        }
    }

    /**
     * A call made outside a request or a write is the application's own: it gets a scope, closed with whether the
     * operation took effect. One made inside runs in that scope, after $nested is recorded.
     *
     * @param class-string<ManualStoreResultContext>|class-string<ManualPurgeResultContext>|class-string<ManualInvalidateResultContext> $result
     * @param callable(): bool                                                                                                          $operation
     */
    public function manual(AbstractContext $open, string $result, callable $operation, AbstractContext|null $nested = null): bool
    {
        if (! $this->logger instanceof TopLevelAwareInterface || ! $this->logger->isTopLevel()) {
            if ($nested !== null) {
                $this->logger->event($nested);
            }

            return $operation();
        }

        $openId = $this->logger->open($open);
        $done = false;
        try {
            return $done = $operation();
        } finally {
            $this->logger->close(new $result($done), $openId);
        }
    }
}
