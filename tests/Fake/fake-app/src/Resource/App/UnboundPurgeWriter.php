<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App;

use BEAR\RepositoryModule\Annotation\Purge;
use BEAR\RepositoryModule\Annotation\Refresh;
use BEAR\Resource\ResourceObject;

/** Names `{tag}`, which its arguments and body may leave without a value */
class UnboundPurgeWriter extends ResourceObject
{
    public static int $writes = 0;

    #[Purge(uri: 'app://self/tag-page?id={tag}')]
    public function onPost(string $id): static
    {
        unset($id);
        self::$writes++;

        return $this;
    }

    #[Refresh(uri: 'app://self/tag-page?id={tag}')]
    public function onPut(string|null $tag = null): static
    {
        unset($tag);
        self::$writes++;

        return $this;
    }

    #[Purge(uri: 'app://self/tag-page?id={tag}')]
    public function onPatch(string $id): static
    {
        self::$writes++;
        TagPage::$version++;
        $this->body = ['tag' => $id];

        return $this;
    }
}
