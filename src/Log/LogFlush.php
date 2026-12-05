<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Log;

use Koriym\SemanticLogger\SemanticLoggerInterface;
use Throwable;

use function error_log;
use function get_debug_type;
use function iterator_to_array;

/**
 * Hands a logger's session to the bound writer, then to each receiver
 *
 * Never throws, so it is safe at shutdown: a failure is reported through `error_log()`.
 * A host that keeps its process across requests calls flush() at the end of each one.
 */
final class LogFlush
{
    /** @var list<LogWriterInterface> */
    private array $writers;

    /** @param iterable<LogWriterInterface> $receivers */
    public function __construct(LogWriterInterface $writer, iterable $receivers = [])
    {
        $this->writers = [$writer, ...iterator_to_array($receivers, false)];
    }

    public function flush(SemanticLoggerInterface $logger): void
    {
        try {
            $log = $logger->flush();
        } catch (Throwable $e) {
            error_log('QueryRepository log: flush failed - ' . $e::class . ': ' . $e->getMessage());

            return;
        }

        foreach ($this->writers as $writer) {
            try {
                $writer->write($log);
            } catch (Throwable $e) {
                error_log('QueryRepository log: flush failed - ' . get_debug_type($writer) . ' - ' . $e::class . ': ' . $e->getMessage());
            }
        }
    }
}
