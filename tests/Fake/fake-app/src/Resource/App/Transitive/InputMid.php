<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;
use FakeVendor\HelloWorld\Input\IdInput;
use Ray\InputQuery\Attribute\Input;

/** input-mid -> c, the id of c read from the body; not cached */
class InputMid extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/c?id={cid}')]
    public function onGet(#[Input] IdInput $input): static
    {
        $this->body = ['cid' => 'input-' . $input->id];

        return $this;
    }
}
