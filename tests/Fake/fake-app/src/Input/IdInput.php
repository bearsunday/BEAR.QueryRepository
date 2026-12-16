<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Input;

use Ray\InputQuery\Attribute\Input;

final class IdInput
{
    public function __construct(
        #[Input]
        public readonly string $id,
    ) {
    }
}
