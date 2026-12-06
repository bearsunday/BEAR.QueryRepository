<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Log;

/** Implemented by loggers that track their open-scope depth; decides whether a direct operation opens a manual scope */
interface TopLevelAwareInterface
{
    public function isTopLevel(): bool;
}
