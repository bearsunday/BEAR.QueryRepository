<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\QueryRepository\Header;
use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\Annotation\Embed;
use BEAR\Resource\ResourceObject;

/** Embeds body-child, which depends on body-parent; body-parent -> c, read from the body, nothing under key:, and a key it sets itself */
#[Cacheable]
class BodyParent extends ResourceObject
{
    public static int $runs = 0;

    #[Embed(rel: 'child', src: 'app://self/transitive/body-child?id={id}')]
    #[DependsOn(uri: 'app://self/transitive/c?id={cid}')]
    #[DependsOn(uri: 'app://self/transitive/c?id={id}', key: 'related')]
    public function onGet(string $id): static
    {
        self::$runs++;
        $this->headers[Header::SURROGATE_KEY] = 'body-parent-key';
        $this->body['id'] = $id;
        $this->body['cid'] = 'parent-' . $id;
        $this->body['related'] = [];

        return $this;
    }
}
