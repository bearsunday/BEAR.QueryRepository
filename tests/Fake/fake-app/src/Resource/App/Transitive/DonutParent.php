<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\RepositoryModule\Annotation\DonutCache;
use BEAR\Resource\Annotation\Embed;
use BEAR\Resource\ResourceObject;

/** Embeds donut-child, which depends on donut-parent; donut-parent -> c, read from the body */
#[DonutCache]
class DonutParent extends ResourceObject
{
    public static int $runs = 0;

    #[Embed(rel: 'child', src: 'app://self/transitive/donut-child?id={id}')]
    #[DependsOn(uri: 'app://self/transitive/c?id={cid}')]
    public function onGet(string $id): static
    {
        self::$runs++;
        $this->body['id'] = $id;
        $this->body['cid'] = 'donut-parent-' . $id;

        return $this;
    }
}
