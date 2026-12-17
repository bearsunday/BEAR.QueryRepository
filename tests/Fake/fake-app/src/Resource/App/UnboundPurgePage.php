<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\Purge;
use BEAR\Resource\ResourceObject;

/** A cached resource whose write names `{tag}` without a value beside a declaration that expands */
#[Cacheable]
class UnboundPurgePage extends ResourceObject
{
    public static int $version = 1;

    public function onGet(string $id): static
    {
        $this->body = ['v' => $id . ':v' . self::$version];

        return $this;
    }

    #[Purge(uri: 'app://self/tag-page?id={id}')]
    #[Purge(uri: 'app://self/tag-page?id={tag}')]
    public function onPut(string $id): static
    {
        unset($id);
        self::$version++;
        TagPage::$version++;

        return $this;
    }
}
