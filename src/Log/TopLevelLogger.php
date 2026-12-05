<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Log;

use Koriym\SemanticLogger\AbstractContext;
use Koriym\SemanticLogger\LogJson;
use Koriym\SemanticLogger\SemanticLogger;
use Koriym\SemanticLogger\SemanticLoggerInterface;
use Override;

use function max;

/**
 * SemanticLogger that counts its open scopes
 *
 * @internal
 */
final class TopLevelLogger implements SemanticLoggerInterface, TopLevelAwareInterface
{
    private readonly SemanticLogger $logger;
    private int $depth = 0;

    public function __construct()
    {
        $this->logger = new SemanticLogger();
    }

    #[Override]
    public function isTopLevel(): bool
    {
        return $this->depth === 0;
    }

    #[Override]
    public function open(AbstractContext $context): string
    {
        $this->depth++;

        return $this->logger->open($context);
    }

    #[Override]
    public function event(AbstractContext $context): void
    {
        $this->logger->event($context);
    }

    #[Override]
    public function close(AbstractContext $context, string $openId): void
    {
        $this->logger->close($context, $openId);
        $this->depth = max(0, $this->depth - 1);
    }

    /** {@inheritDoc} */
    #[Override]
    public function flush(array $links = []): LogJson
    {
        $this->depth = 0;

        return $this->logger->flush($links);
    }
}
