<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal;

use BEAR\QueryRepository\Internal\NamedParam\NamedParams;
use BEAR\QueryRepository\ResourceState;
use BEAR\QueryRepository\ResourceStorageInterface;
use BEAR\Resource\ResourceInterface;
use BEAR\Resource\ResourceObject;

use function array_keys;
use function explode;
use function method_exists;
use function uri_template;

/**
 * The resources that the #[ResourceParam] declarations of a resource's onGet() read
 *
 * @internal
 */
final readonly class ResourceParamSources
{
    public function __construct(
        private ResourceInterface $resource,
        private ResourceStorageInterface $storage,
        private CacheTags $cacheTags,
    ) {
    }

    /** @return list<ResourceObject> new instances that have not run, with the headers of their stored entry */
    public function __invoke(ResourceObject $ro): array
    {
        $sources = [];
        foreach ($this->uris($ro) as $uri) {
            $source = $this->resource->newInstance($uri);
            $state = $this->storage->get($source->uri);
            if ($state instanceof ResourceState) {
                $source->headers = $state->headers;
            }

            $sources[] = $source;
        }

        return $sources;
    }

    public function tags(ResourceObject $ro): TagSet
    {
        $tags = new TagSet();
        foreach ($this($ro) as $source) {
            $tags = $tags->merge($this->cacheTags->tags($source));
        }

        return $tags;
    }

    /** @return list<string> the URI of each resource read, without the fragment that names the value */
    public function uris(ResourceObject $ro): array
    {
        if (! method_exists($ro, 'onGet')) {
            return [];
        }

        $uris = [];
        foreach (NamedParams::onGet($ro)->resourceParams as $resourceParam) {
            $uri = $resourceParam->templated === true ? uri_template($resourceParam->uri, $ro->uri->query) : $resourceParam->uri;
            $uris[explode('#', $uri, 2)[0]] = true;
        }

        return array_keys($uris);
    }
}
