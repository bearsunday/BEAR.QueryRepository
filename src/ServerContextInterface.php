<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\Sunday\Extension\Server\ServerContextInterface as SundayServerContextInterface;

interface ServerContextInterface extends SundayServerContextInterface
{
    /** Whether the key exists in the server context */
    public function has(string $key): bool;
}
