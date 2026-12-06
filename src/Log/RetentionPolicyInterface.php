<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Log;

use Koriym\SemanticLogger\LogJson;

/**
 * Decides whether a flushed session is worth writing
 *
 * The decision keeps or drops the complete session: its value lies in the correlation between entries.
 */
interface RetentionPolicyInterface
{
    public function keeps(LogJson $log): bool;
}
