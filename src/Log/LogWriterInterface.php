<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Log;

use Koriym\SemanticLogger\LogJson;

/** Destination of a flushed log session */
interface LogWriterInterface
{
    public function write(LogJson $log): void;
}
