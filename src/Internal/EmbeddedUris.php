<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal;

use BEAR\QueryRepository\Internal\NamedParam\NamedParams;
use BEAR\Resource\AbstractRequest;
use BEAR\Resource\Annotation\Embed;
use BEAR\Resource\Exception\ResourceNotFoundException;
use BEAR\Resource\Exception\SchemeException;
use BEAR\Resource\ResourceInterface;
use BEAR\Resource\ResourceObject;
use ReflectionMethod;

use function array_intersect;
use function array_keys;
use function method_exists;
use function str_starts_with;
use function uri_template;

/**
 * The URIs BEAR.Resource embeds from the #[Embed] on a resource's onGet(): every _self, and the last under each other rel
 *
 * @internal
 */
final readonly class EmbeddedUris
{
    private const string SELF_LINK = '_self';

    public function __construct(
        private UriTemplates $uriTemplates,
        private ResourceInterface $resource,
    ) {
    }

    /**
     * Each rel is read from the request the body holds under it, which onGet() can change, as with addQuery(); a _self keeps none.
     *
     * @param list<string>|null $holes what a stored donut embeds again, read in place of each rel
     *
     * @return list<string>|null null when one of them cannot be read
     */
    public function __invoke(ResourceObject $ro, array|null $holes = null): array|null
    {
        $onGet = NamedParams::onGet($ro);
        $arguments = $onGet->arguments($ro->uri->query);
        $bound = array_keys($onGet->resourceParams);
        $uris = [];
        $byRel = [];
        foreach ((new ReflectionMethod($ro, 'onGet'))->getAttributes(Embed::class) as $attribute) {
            $embed = $attribute->newInstance();
            $src = str_starts_with($embed->src, '/') ? "{$ro->uri->scheme}://{$ro->uri->host}{$embed->src}" : $embed->src;
            if ($embed->rel !== self::SELF_LINK) {
                $byRel[$embed->rel] = $src;

                continue;
            }

            if ($this->isBound($src, $bound)) {
                return null;
            }

            $uris[] = uri_template($src, $arguments);
        }

        if ($holes !== null) {
            return [...$uris, ...$holes];
        }

        $body = (array) $ro->body;
        foreach ($byRel as $rel => $src) {
            /** @psalm-suppress MixedAssignment */
            $request = $body[$rel] ?? null;
            $uri = $request instanceof AbstractRequest ? $request->toUri() : $this->expandedSrc($src, $arguments, $bound);
            if ($uri === null) {
                return null;
            }

            $uris[] = $uri;
        }

        return $uris;
    }

    /**
     * @param array<string, mixed> $arguments
     * @param list<string>         $bound
     *
     * @return string|null null when only onGet() can complete the request: the src takes a #[ResourceParam] variable,
     *                     or lacks a parameter the embedded resource requires
     */
    private function expandedSrc(string $src, array $arguments, array $bound): string|null
    {
        if ($this->isBound($src, $bound)) {
            return null;
        }

        $uri = uri_template($src, $arguments);
        try {
            $embedded = $this->resource->newInstance($uri);
        } catch (ResourceNotFoundException | SchemeException) {
            return $uri;
        }

        return method_exists($embedded, 'onGet') && NamedParams::onGet($embedded)->lacking($embedded->uri->query) !== [] ? null : $uri;
    }

    /** @param list<string> $bound */
    private function isBound(string $src, array $bound): bool
    {
        return array_intersect($this->uriTemplates->variables($src), $bound) !== [];
    }
}
