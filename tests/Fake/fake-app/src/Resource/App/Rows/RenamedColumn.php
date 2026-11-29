<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Rows;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** Rows that name the article ID `article_id`, beside an argument named as the template's variable */
#[Cacheable]
class RenamedColumn extends ResourceObject
{
    #[DependsOn(uri: 'app://self/rows/item?id={id}', key: 'articles')]
    public function onGet(int $id): static
    {
        $this->body['articles'] = [['article_id' => 1], ['article_id' => 2]];

        return $this;
    }
}
