<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Log;

use Koriym\SemanticLogger\SemanticLoggerInterface;
use Override;
use Throwable;

use function assert;
use function error_log;
use function get_debug_type;
use function is_array;
use function register_shutdown_function;

/**
 * Flushes at process shutdown: the request's end where a process serves one request
 *
 * Shutdown runs after the response is written and after `exit()`, which is what makes it the
 * boundary LogSinkInterface describes.
 *
 * Diagnostics go to `error_log()`, never `trigger_error()`. Arming happens while the injector
 * builds the logger, and a host with a strict error handler turns a warning raised there into
 * an exception thrown out of the provider - which would take down the very hosts this class
 * declines to serve.
 *
 * @internal
 * @deprecated No longer used: the log modules record with one logger per process and flush it with {@see LogFlush}.
 */
final class ShutdownFlush implements LogSinkInterface
{
    /** Refused once for this process; later arm() calls keep refusing without re-checking */
    private bool $refused = false;

    /** The session the registered callback will flush; non-null once armed */
    private SemanticLoggerInterface|null $armedLogger = null;

    /** @var list<LogWriterInterface> */
    private array $receivers = [];

    /** @param iterable<LogWriterInterface> $receivers writers after the bound one; the log modules pass the LogWriterInterface set */
    public function __construct(
        private LogWriterInterface $writer,
        private ConcurrentRuntimeInterface $runtime,
        iterable $receivers = [],
    ) {
        // Copied now so no Map or generator, nor the injector behind it, is serialized
        foreach ($receivers as $receiver) {
            $this->receivers[] = $receiver;
        }
    }

    /**
     * Carry the configuration, never the arming or the refusal
     *
     * A compiled app is serialized once; a captured `armedLogger` or `refused` would keep every
     * process restored from that snapshot from registering its own flush.
     *
     * @return array{writer: LogWriterInterface, runtime: ConcurrentRuntimeInterface, receivers: list<LogWriterInterface>}
     */
    public function __serialize(): array
    {
        return ['writer' => $this->writer, 'runtime' => $this->runtime, 'receivers' => $this->receivers];
    }

    /** @param array{writer?: mixed, runtime?: mixed, receivers?: mixed} $data */
    public function __unserialize(array $data): void
    {
        $writer = $data['writer'] ?? null;
        $runtime = $data['runtime'] ?? null;
        $receivers = $data['receivers'] ?? [];
        assert($writer instanceof LogWriterInterface);
        assert($runtime instanceof ConcurrentRuntimeInterface);
        assert(is_array($receivers));
        $this->writer = $writer;
        $this->runtime = $runtime;
        $this->receivers = [];
        foreach ($receivers as $receiver) {
            assert($receiver instanceof LogWriterInterface);
            $this->receivers[] = $receiver;
        }

        $this->refused = false;
        $this->armedLogger = null;
    }

    #[Override]
    public function arm(SemanticLoggerInterface $logger): bool
    {
        if ($this->refused) {
            return false;
        }

        if ($this->armedLogger !== null) {
            if ($logger !== $this->armedLogger) {
                error_log(
                    'QueryRepository log: a second logger armed an already-armed sink, so its session '
                    . 'will never be flushed. Bind SemanticLoggerInterface annotated with #[CacheLog] '
                    . 'in Scope::SINGLETON.',
                );
            }

            return true;
        }

        if ($this->runtime->isConcurrent()) {
            $this->refused = true;
            error_log(
                'QueryRepository log: a shutdown flush is unsafe on a concurrent runtime - shutdown '
                . 'arrives once per worker, so sessions would accumulate and concurrent requests share '
                . 'one. Recording is off here; bind a request-scoped LogSinkInterface to record.',
            );

            return false;
        }

        $this->armedLogger = $logger;
        register_shutdown_function(fn () => $this->flush($logger));

        return true;
    }

    #[Override]
    public function flush(SemanticLoggerInterface $logger): void
    {
        // The log is a side channel: a failing destination must not change how the request ended or
        // keep the next one from the session. Thrown from a shutdown callback it would be a fatal.
        try {
            $log = $logger->flush();
        } catch (Throwable $e) {
            error_log('QueryRepository log: flush failed - ' . $e::class . ': ' . $e->getMessage());

            return;
        }

        foreach ([$this->writer, ...$this->receivers] as $writer) {
            try {
                $writer->write($log);
            } catch (Throwable $e) {
                error_log('QueryRepository log: flush failed - ' . get_debug_type($writer) . ' - ' . $e::class . ': ' . $e->getMessage());
            }
        }
    }
}
