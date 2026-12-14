<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\QueryRepository\Header;
use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceInterface;
use BEAR\Resource\ResourceObject;

/** The first run embeds a request to its own URI; the second run depends on c?id=self-b and is not stored */
#[Cacheable]
class SelfEmbed extends ResourceObject
{
    public static int $runs = 0;

    public function __construct(
        private readonly ResourceInterface $resource,
    ) {
    }

    #[DependsOn(uri: 'app://self/transitive/c?id={cid}')]
    public function onGet(string $id): static
    {
        self::$runs++;
        if (self::$runs > 1) {
            $this->headers[Header::CACHE_CONTROL] = 'private';
            $this->body = ['cid' => 'self-b'];

            return $this;
        }

        $this->body = ['cid' => 'self-a', 'self' => $this->resource->get->uri('app://self/transitive/self-embed')->withQuery(['id' => $id])->request()];

        return $this;
    }
}
