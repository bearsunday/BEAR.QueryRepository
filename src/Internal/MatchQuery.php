<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal;

use BEAR\QueryRepository\Exception\UnmatchedQuery;
use BEAR\QueryRepository\MatchQueryInterface;
use BEAR\Resource\ResourceObject;
use Override;

use function sprintf;

/**
 * Reads each onGet() parameter by name or its snake_case key (`user_id` for `$userId`); a #[ResourceParam] one only if the query holds it
 *
 * @internal
 * @psalm-suppress DeprecatedInterface
 */
final class MatchQuery implements MatchQueryInterface
{
    /** {@inheritDoc} */
    #[Override]
    public function __invoke(ResourceObject $ro): array
    {
        $getQuery = [];
        $query = $ro->uri->query;
        foreach (OnGetParameters::of($ro)->all() as $parameter) {
            $key = $parameter->bindingKey($query);
            if ($key === null) {
                if ($parameter->hasDefault() || $parameter->isBound) {
                    continue;
                }

                throw new UnmatchedQuery(sprintf("%s %s://%s%s has no '%s'", $ro->uri->method, $ro->uri->scheme, $ro->uri->host, $ro->uri->path, $parameter->name));
            }

            /** @psalm-suppress MixedAssignment */
            $getQuery[$parameter->name] = $query[$key];
        }

        return $getQuery;
    }
}
