<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Log;

use Koriym\SemanticLogger\NullSemanticLogger;
use Koriym\SemanticLogger\SemanticLoggerInterface;
use Override;
use Ray\Di\Di\Set;
use Ray\Di\MultiBinding\Map;
use Ray\Di\ProviderInterface;

use function class_exists;
use function error_log;
use function getenv;
use function register_shutdown_function;

/**
 * The recording logger of a log module, flushed when the process shuts down
 *
 * @implements ProviderInterface<SemanticLoggerInterface>
 * @internal
 */
final class CacheLoggerProvider implements ProviderInterface
{
    /** A string, so static analysis needs no ext-swoole */
    private const SWOOLE_COROUTINE = 'Swoole\Coroutine';

    /** @param Map<LogWriterInterface> $receivers */
    public function __construct(
        private LogWriterInterface $writer,
        #[Set(LogWriterInterface::class)]
        private Map $receivers,
    ) {
    }

    /** @psalm-suppress TypeDoesNotContainType, MixedMethodCall */
    #[Override]
    public function get(): SemanticLoggerInterface
    {
        $coroutine = self::SWOOLE_COROUTINE;
        // Shutdown ends a worker there, not a request: nothing would drain a session per request
        if (getenv('RR_MODE', true) !== false || (class_exists($coroutine, false) && $coroutine::getCid() > 0)) {
            error_log('QueryRepository log: recording is off on RoadRunner and in a Swoole coroutine, where shutdown is not the end of a request. To record, bind SemanticLoggerInterface with #[CacheLog] and call LogFlush::flush() at the end of each request.');

            return new NullSemanticLogger();
        }

        $logger = new TopLevelLogger();
        $flush = new LogFlush($this->writer, $this->receivers->getIterator());
        register_shutdown_function(static fn () => $flush->flush($logger));

        return $logger;
    }
}
