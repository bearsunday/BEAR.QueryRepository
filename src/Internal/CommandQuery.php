<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal;

use BEAR\QueryRepository\Internal\NamedParam\NamedParams;
use BEAR\Resource\AbstractUri;
use BEAR\Resource\ResourceObject;

/** @internal */
final readonly class CommandQuery
{
    /** The resource's URI without its query, which holds the values the write was sent */
    public function withoutQuery(ResourceObject $ro): string
    {
        return "{$ro->uri->scheme}://{$ro->uri->host}{$ro->uri->path}";
    }

    /**
     * The URIs whose tags are the resource's own key: its onGet() query without default-valued parameters, and its snake_case spelling.
     *
     * @param array<string, mixed> $getQuery
     *
     * @return list<AbstractUri>
     */
    public function ownUris(ResourceObject $ro, array $getQuery): array
    {
        $baseQuery = $snakeQuery = [];
        foreach (NamedParams::onGet($ro)->keys as $key) {
            if (! $key->isRequired || ! isset($getQuery[$key->name])) {
                continue;
            }

            /** @psalm-suppress MixedAssignment */
            $baseQuery[$key->name] = $snakeQuery[$key->snakeName] = $getQuery[$key->name];
        }

        $delUri = clone $ro->uri;
        $delUri->query = $baseQuery;
        if ($snakeQuery === $baseQuery) {
            return [$delUri];
        }

        $snakeUri = clone $ro->uri;
        $snakeUri->query = $snakeQuery;

        return [$delUri, $snakeUri];
    }
}
