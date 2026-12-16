<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\Resource\ResourceObject;
use FakeVendor\HelloWorld\Input\IdInput;
use Ray\InputQuery\Attribute\Input;

/** A cached resource whose onGet() reads its id through an #[Input] */
#[Cacheable]
class InputItem extends ResourceObject
{
    /** @var array<string, string> by id; static, so the new instance the refresh after a write creates sees the write */
    public static array $names = [];

    public function onGet(#[Input] IdInput $input): static
    {
        $this->body = ['id' => $input->id, 'name' => self::$names[$input->id] ?? ''];

        return $this;
    }

    public function onPut(string $id, string $name): static
    {
        self::$names[$id] = $name;

        return $this;
    }
}
