<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\PurgeAll;
use BEAR\RepositoryModule\Annotation\Refresh;
use BEAR\Resource\ResourceObject;

#[Cacheable]
class CacheableSiteSetting extends ResourceObject
{
    public static int $version = 1;

    public function onGet(): static
    {
        $this->body = ['version' => self::$version];

        return $this;
    }

    #[PurgeAll]
    #[Refresh(uri: 'app://self/tag-page?id=b')]
    public function onPut(): static
    {
        self::$version++;
        TagPage::$version++;

        return $this;
    }
}
