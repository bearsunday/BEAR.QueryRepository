<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Log;

use Override;
use Ray\Di\Di\Set;
use Ray\Di\MultiBinding\Map;
use Ray\Di\ProviderInterface;

/**
 * @implements ProviderInterface<LogFlush>
 * @internal
 */
final class LogFlushProvider implements ProviderInterface
{
    /** @param Map<LogWriterInterface> $receivers */
    public function __construct(
        private LogWriterInterface $writer,
        #[Set(LogWriterInterface::class)]
        private Map $receivers,
    ) {
    }

    #[Override]
    public function get(): LogFlush
    {
        return new LogFlush($this->writer, $this->receivers->getIterator());
    }
}
