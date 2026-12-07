<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use ArrayAccess;
use BEAR\Resource\RenderInterface;
use BEAR\Resource\ResourceObject;
use Override;
use Traversable;

use function assert;
use function http_build_query;
use function is_array;
use function iterator_to_array;

/** Renders each row of an object body in place, in order, so a row is rendered before an embed after it */
final class FakeInPlaceRenderer implements RenderInterface
{
    #[Override]
    public function render(ResourceObject $ro): string
    {
        $body = $ro->body;
        assert($body instanceof ArrayAccess && $body instanceof Traversable);
        $ro->view = '';
        foreach (iterator_to_array($body) as $key => $value) {
            if (is_array($value)) {
                $body[$key] = http_build_query($value);
            }

            $ro->view .= (string) $body[$key];
        }

        return $ro->view;
    }
}
