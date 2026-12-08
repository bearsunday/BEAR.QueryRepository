<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\QueryRepository\FakeInPlaceRenderer;
use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;
use Generator;

/** generator-x -> generator-y -> generator-x and generator-x -> c, read from a body that is a generator */
#[Cacheable]
class GeneratorX extends ResourceObject
{
    #[DependsOn(uri: 'app://self/transitive/generator-y?id={next}')]
    #[DependsOn(uri: 'app://self/transitive/c?id={cid}')]
    public function onGet(string $id): static
    {
        $this->body = (static function () use ($id): Generator {
            yield ['next' => $id, 'cid' => 'generator-' . $id];
        })();
        $this->setRenderer(new FakeInPlaceRenderer());

        return $this;
    }
}
