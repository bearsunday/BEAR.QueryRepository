<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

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
     * The URIs whose tags are the resource's own key: its onGet() query without the default-valued parameters, as
     * BaseUriTag drops them, and its snake_case spelling, which a GET stored under the snake_case key keeps in its
     * group tag
     *
     * @param array<string, mixed> $getQuery what MatchQueryInterface read from the resource's URI
     *
     * @return list<AbstractUri>
     */
    public function ownUris(ResourceObject $ro, array $getQuery): array
    {
        $baseQuery = $snakeQuery = [];
        foreach (OnGetParameters::of($ro)->required() as $parameter) {
            if (! isset($getQuery[$parameter->name])) {
                continue;
            }

            /** @psalm-suppress MixedAssignment */
            $baseQuery[$parameter->name] = $snakeQuery[$parameter->snakeName] = $getQuery[$parameter->name];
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
