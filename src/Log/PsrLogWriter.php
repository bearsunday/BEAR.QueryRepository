<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Log;

use Koriym\SemanticLogger\LogJson;
use Override;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

/**
 * Hands a kept session to the application's PSR-3 logger, with the tree under `log` in the context.
 *
 * Severity is configuration: retention was already decided by the retention policy.
 */
final class PsrLogWriter implements LogWriterInterface
{
    public function __construct(
        private LoggerInterface $logger,
        private string $level = LogLevel::INFO,
        private string $message = 'query_repository_log',
    ) {
    }

    #[Override]
    public function write(LogJson $log): void
    {
        if ($log->records === []) {
            return; // nothing was recorded
        }

        $this->logger->log($this->level, $this->message, ['log' => $log->jsonSerialize()]);
    }
}
