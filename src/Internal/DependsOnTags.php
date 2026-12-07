<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal;

use BEAR\QueryRepository\ResourceState;
use BEAR\QueryRepository\ResourceStorageInterface;
use BEAR\QueryRepository\UriTagInterface;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\Annotation\Embed;
use BEAR\Resource\Exception\ResourceNotFoundException;
use BEAR\Resource\Exception\SchemeException;
use BEAR\Resource\ResourceInterface;
use BEAR\Resource\ResourceObject;
use BEAR\Resource\Uri;
use Closure;
use ReflectionClass;
use ReflectionMethod;

use function array_keys;
use function array_map;
use function array_merge;
use function array_values;
use function in_array;
use function is_array;
use function method_exists;
use function serialize;
use function sprintf;
use function str_starts_with;
use function uri_template;

/**
 * The tag of each URI a resource's #[DependsOn] declarations expand to, and the tags that URI depends on in turn; a class's declarations are read once
 *
 * @internal
 */
final class DependsOnTags
{
    private const SELF_LINK = '_self';

    /** @var array<class-string, list<DependsOn>> */
    private array $onGet = [];

    /** @var array<string, ResourceObject|true> by URI, the resource being stored, read from the body it returned, or true while it is run; neither is run again */
    private array $inProgress = [];

    public function __construct(
        private readonly DependsOnRows $rows,
        private readonly UriTemplates $uriTemplates,
        private readonly UriTagInterface $uriTag,
        private readonly ResourceInterface $resource,
        private readonly ResourceStorageInterface $storage,
    ) {
    }

    /** @return TagSet|null what onGet() declares; null when it declares nothing */
    public function declared(ResourceObject $ro): TagSet|null
    {
        $onGet = $this->onGet[$ro::class] ??= $this->declarations($ro);
        if ($onGet === []) {
            return null;
        }

        $visited = [(string) $ro->uri => true];

        return new TagSet($this->tags($this->fromResult($ro, $onGet), $visited));
    }

    /**
     * While $collect runs, a dependency on $ro is read from the body $ro returned.
     *
     * @param Closure(): void $collect
     */
    public function storing(ResourceObject $ro, Closure $collect): void
    {
        $uri = (string) $ro->uri;
        $outer = $this->inProgress[$uri] ?? null;
        $this->inProgress[$uri] = $ro;
        try {
            $collect();
        } finally {
            if ($outer === null) {
                unset($this->inProgress[$uri]);
            } else {
                $this->inProgress[$uri] = $outer;
            }
        }
    }

    /**
     * @param list<string>        $uris
     * @param array<string, true> $visited the URIs whose dependencies are already read, so a cycle ends. Different URIs can share a tag.
     *
     * @return list<string>
     */
    private function tags(array $uris, array &$visited): array
    {
        $tags = [];
        foreach ($uris as $uri) {
            $dependency = new Uri($uri);
            $tags[] = ($this->uriTag)($dependency);
            $key = (string) $dependency;
            if (isset($visited[$key])) {
                continue;
            }

            $visited[$key] = true;
            $tags = [...$tags, ...$this->dependenciesOf($uri, $visited)];
        }

        return $tags;
    }

    /**
     * The keys of the URI's stored entry; without one, what its #[DependsOn] and #[Embed] name from its query, or from its body while it is stored.
     * A declaration that names nothing from the query needs the body: the URI is then run, and stored when it is #[Cacheable].
     *
     * @param array<string, true> $visited
     *
     * @return list<string>
     */
    private function dependenciesOf(string $uri, array &$visited): array
    {
        try {
            $ro = $this->resource->newInstance($uri);
        } catch (ResourceNotFoundException | SchemeException) {
            return [];
        }

        $state = $this->storage->get($ro->uri);
        if ($state instanceof ResourceState) {
            return TagSet::ofHeaders($state->headers)->toArray();
        }

        if (! method_exists($ro, 'onGet')) {
            return [];
        }

        $inProgress = $this->inProgress[(string) $ro->uri] ?? null;
        if ($inProgress instanceof ResourceObject) {
            $ro = $inProgress;
        }

        $onGet = $this->onGet[$ro::class] ??= $this->declarations($ro);
        $expanded = $this->expanded($ro, $onGet);
        if (in_array([], $expanded, true) && $inProgress === null) {
            $ro = $this->run((string) $ro->uri);
            $state = $this->storage->get($ro->uri);
            if ($state instanceof ResourceState) {
                return TagSet::ofHeaders($state->headers)->toArray();
            }

            $expanded = $this->expanded($ro, $onGet);
        }

        return $this->tags([...array_merge(...$expanded), ...$this->embedded($ro)], $visited);
    }

    private function run(string $uri): ResourceObject
    {
        $this->inProgress[$uri] = true;
        try {
            return $this->resource->get($uri);
        } finally {
            unset($this->inProgress[$uri]);
        }
    }

    /** @return list<string> the URIs BEAR.Resource embeds from the #[Embed] on onGet(): every _self, and the last under each other rel */
    private function embedded(ResourceObject $ro): array
    {
        $arguments = $this->arguments($ro, OnGetParameters::of($ro));
        $selfLinks = [];
        $byRel = [];
        foreach ((new ReflectionMethod($ro, 'onGet'))->getAttributes(Embed::class) as $attribute) {
            $embed = $attribute->newInstance();
            $src = str_starts_with($embed->src, '/') ? "{$ro->uri->scheme}://{$ro->uri->host}{$embed->src}" : $embed->src;
            $uri = uri_template($src, $arguments);
            if ($embed->rel === self::SELF_LINK) {
                $selfLinks[] = $uri;

                continue;
            }

            $byRel[$embed->rel] = $uri;
        }

        return [...$selfLinks, ...array_values($byRel)];
    }

    /** @return list<DependsOn> the declarations on onGet(), including an onGet() the class overrides, each URI and key once */
    private function declarations(ResourceObject $ro): array
    {
        $declarations = [];
        for ($ref = new ReflectionClass($ro); $ref !== false && $ref->hasMethod('onGet'); $ref = $ref->getParentClass()) {
            foreach ($ref->getMethod('onGet')->getAttributes(DependsOn::class) as $attribute) {
                $dependsOn = $attribute->newInstance();
                $declarations[serialize([$dependsOn->uri, $dependsOn->key])] ??= $dependsOn;
            }
        }

        return array_values($declarations);
    }

    /**
     * @param list<DependsOn> $declarations
     *
     * @return list<string> the URIs
     */
    private function fromResult(ResourceObject $ro, array $declarations): array
    {
        return array_merge(...$this->expanded($ro, $declarations));
    }

    /**
     * @param list<DependsOn> $declarations
     *
     * @return list<list<string>> the URIs of each declaration
     */
    private function expanded(ResourceObject $ro, array $declarations): array
    {
        $onGet = OnGetParameters::of($ro);
        $source = sprintf('%s onGet()', (string) $ro->uri);
        $expansion = new DependsOnExpansion($this->uriTemplates, $source, is_array($ro->body) ? $ro->body : [], $this->arguments($ro, $onGet), $onGet->names(), array_keys($onGet->bound()));

        return array_map(fn (DependsOn $dependsOn): array => $expansion->uris($dependsOn, $this->rows->of($ro, $dependsOn->key)), $declarations);
    }

    /** @return array<string, mixed> the onGet() arguments read back from the query and the defaults */
    private function arguments(ResourceObject $ro, OnGetParameters $onGet): array
    {
        $query = $ro->uri->query;
        $arguments = [];
        foreach ($onGet->all() as $parameter) {
            // #[ResourceParam] fills it from another resource whatever the query holds, so its value cannot be read back
            if ($parameter->isBound) {
                continue;
            }

            $key = $parameter->presentKey($query);
            if ($key !== null || $parameter->hasDefault()) {
                /** @psalm-suppress MixedAssignment */
                $arguments[$parameter->name] = $key !== null ? $query[$key] : $parameter->default();
            }
        }

        return $arguments;
    }
}
