<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App;

use BEAR\RepositoryModule\Annotation\Purge;
use BEAR\RepositoryModule\Annotation\PurgeAll;
use BEAR\RepositoryModule\Annotation\Refresh;
use BEAR\Resource\Code;
use BEAR\Resource\ResourceObject;

/** Not #[Cacheable] and no onGet(): an admin write that stores nothing of its own */
class SiteSetting extends ResourceObject
{
    public static int $writes = 0;

    #[PurgeAll]
    public function onPut(): static
    {
        return $this->write();
    }

    #[Purge(uri: 'app://self/tag-page?id=a')]
    #[PurgeAll]
    #[Refresh(uri: 'app://self/tag-page?id=b')]
    public function onPatch(): static
    {
        return $this->write();
    }

    #[PurgeAll]
    public function onDelete(): static
    {
        $this->code = Code::BAD_REQUEST;

        return $this->write();
    }

    private function write(): static
    {
        self::$writes++;
        TagPage::$version++;

        return $this;
    }
}
