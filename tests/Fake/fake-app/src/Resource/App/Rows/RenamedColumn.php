<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Rows;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** Rows that name the article ID `article_id`, or hold it as an array, beside an argument named as the template's variable */
#[Cacheable]
class RenamedColumn extends ResourceObject
{
    #[DependsOn(uri: 'app://self/rows/item?id={id}', key: 'articles')]
    public function onGet(int $id, string $shape = 'renamed'): static
    {
        $this->body['articles'] = $shape === 'nested' ? [['id' => ['a' => 1]]] : [['article_id' => 1], ['article_id' => 2]];

        return $this;
    }
}
