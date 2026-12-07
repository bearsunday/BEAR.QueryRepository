<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** donut-child -> donut-parent, which embeds donut-child */
#[Cacheable]
class DonutChild extends ResourceObject
{
    public static int $runs = 0;

    #[DependsOn(uri: 'app://self/transitive/donut-parent?id={id}')]
    public function onGet(string $id): static
    {
        self::$runs++;
        $this->body = ['id' => $id];

        return $this;
    }
}
