<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Rows;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;

/** Rows that hold neither variable of the template, one of which is an argument */
#[Cacheable]
class RowMissingPair extends ResourceObject
{
    #[DependsOn(uri: 'app://self/rows/article?ulid={channelId}-{ulid}', key: 'articles')]
    public function onGet(string $channelId): static
    {
        $this->body['articles'] = [['id' => 1], ['id' => 2]];

        return $this;
    }
}
