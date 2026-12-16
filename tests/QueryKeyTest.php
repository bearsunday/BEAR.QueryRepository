<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\QueryRepository\Internal\NamedParam\QueryKey;
use PHPUnit\Framework\TestCase;
use ReflectionFunction;

final class QueryKeyTest extends TestCase
{
    public function testSnakeName(): void
    {
        $parameters = (new ReflectionFunction(static fn (int $userId, int $URLValue, int $token): int => $userId + $URLValue + $token))->getParameters();
        $snakeNames = [];
        foreach ($parameters as $parameter) {
            $snakeNames[] = QueryKey::requiredParam($parameter)->snakeName;
        }

        $this->assertSame(['user_id', 'u_r_l_value', 'token'], $snakeNames);
    }
}
