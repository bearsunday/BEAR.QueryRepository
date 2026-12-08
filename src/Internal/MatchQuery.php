<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal;

use BEAR\QueryRepository\Exception\UnmatchedQuery;
use BEAR\QueryRepository\Internal\NamedParam\NamedParams;
use BEAR\QueryRepository\MatchQueryInterface;
use BEAR\Resource\ResourceObject;
use Override;

use function sprintf;

/**
 * Reads the onGet() arguments the query names: a parameter by name or its snake_case key (`user_id` for `$userId`), and each scalar #[Input] field by name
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
        foreach (NamedParams::onGet($ro)->keys as $key) {
            $spelling = $key->spellingIn($query);
            if ($spelling === null) {
                if (! $key->isRequired) {
                    continue;
                }

                throw new UnmatchedQuery(sprintf("%s %s://%s%s has no '%s'", $ro->uri->method, $ro->uri->scheme, $ro->uri->host, $ro->uri->path, $key->name));
            }

            /** @psalm-suppress MixedAssignment */
            $getQuery[$key->name] = $query[$spelling];
        }

        return $getQuery;
    }
}
