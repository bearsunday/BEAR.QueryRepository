<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;
use FakeVendor\HelloWorld\Input\IdInput;
use Ray\InputQuery\Attribute\Input;

/** input-field -> c, the id of c read from a field of its #[Input] */
#[Cacheable]
class InputField extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/c?id={id}')]
    public function onGet(#[Input] IdInput $input): static
    {
        $this->body = ['name' => 'input-' . $input->id];

        return $this;
    }
}
