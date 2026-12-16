<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\Resource\Annotation\Embed;
use BEAR\Resource\ResourceObject;

/** missing-mid embeds a URI with no resource behind it, so its own GET fails; not cached */
class MissingMid extends ResourceObject
{
    #[Embed(rel: 'missing', src: 'app://self/transitive/missing')]
    public function onGet(): static
    {
        return $this;
    }
}
