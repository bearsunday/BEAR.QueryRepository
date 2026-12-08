<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use Ray\InputQuery\Attribute\Input;

final class FakeFilterInput
{
    public function __construct(
        #[Input]
        public readonly string|null $tag,
    ) {
    }
}
