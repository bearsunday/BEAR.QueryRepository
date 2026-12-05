<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Log;

use Override;
use Ray\Di\Di\Set;
use Ray\Di\MultiBinding\Map;
use Ray\Di\ProviderInterface;

/**
 * ShutdownFlush with every writer added to the LogWriterInterface set
 *
 * The set is injected here, not into ShutdownFlush, so an app that binds ShutdownFlush directly needs no set.
 *
 * @implements ProviderInterface<ShutdownFlush>
 * @internal
 * @deprecated No longer used: the log modules record with one logger per process and flush it with {@see LogFlush}.
 */
final class ShutdownFlushProvider implements ProviderInterface
{
    /** @param Map<LogWriterInterface> $receivers */
    public function __construct(
        private LogWriterInterface $writer,
        #[Set(LogWriterInterface::class)]
        private Map $receivers,
        private ConcurrentRuntimeInterface $runtime,
    ) {
    }

    #[Override]
    public function get(): ShutdownFlush
    {
        return new ShutdownFlush($this->writer, $this->runtime, $this->receivers->getIterator());
    }
}
