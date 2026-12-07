<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal;

use BEAR\QueryRepository\ResourceDonut;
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
 * @psalm-type Returned = array{ro: ResourceObject, keys: list<string>, declared: list<string>, embedded: list<string>}
 * @internal
 */
final class DependsOnTags
{
    private const SELF_LINK = '_self';

    /** @var array<class-string, list<DependsOn>> */
    private array $onGet = [];

    /** @var array<string, Returned|true> by locator, what a resource being stored returned, or true while it is run; neither is run again */
    private array $inProgress = [];

    /** @var array<string, ResourceObject> by locator, what each URI run returned */
    private array $ran = [];
    private int $depth = 0;

    public function __construct(
        private readonly DependsOnRows $rows,
        private readonly UriTemplates $uriTemplates,
        private readonly UriTagInterface $uriTag,
        private readonly ResourceInterface $resource,
        private readonly ResourceStorageInterface $storage,
        private readonly CacheIdentityFactory $identityFactory,
    ) {
    }

    /** @return TagSet|null what onGet() declares; null when it declares nothing */
    public function declared(ResourceObject $ro): TagSet|null
    {
        $onGet = $this->onGet[$ro::class] ??= $this->declarations($ro);
        if ($onGet === []) {
            return null;
        }

        $id = $this->identityFactory->locator($ro->uri);
        $returned = $this->inProgress[$id] ?? null;
        $uris = is_array($returned) && $returned['ro'] === $ro ? $returned['declared'] : $this->fromResult($ro, $onGet);

        return $this->walk(function () use ($id, $uris): TagSet {
            $visited = [$id => true];

            return new TagSet($this->tags($uris, $visited));
        });
    }

    /**
     * What $ro returned is read before $collect runs, as rendering can change the body; until $collect returns, declared($ro) and a dependency on $ro read that.
     *
     * @param Closure(): T $collect
     *
     * @return T
     *
     * @template T
     */
    public function storing(ResourceObject $ro, Closure $collect): mixed
    {
        $id = $this->identityFactory->locator($ro->uri);
        $outer = $this->inProgress[$id] ?? null;
        $this->inProgress[$id] = $this->returned($ro);
        try {
            return $this->walk($collect);
        } finally {
            if ($outer === null) {
                unset($this->inProgress[$id]);
            } else {
                $this->inProgress[$id] = $outer;
            }
        }
    }

    /**
     * A URI run during the walk is not run again until the outermost walk returns.
     *
     * @param Closure(): T $walk
     *
     * @return T
     *
     * @template T
     */
    private function walk(Closure $walk): mixed
    {
        $this->depth++;
        try {
            return $walk();
        } finally {
            $this->depth--;
            if ($this->depth === 0) {
                $this->ran = [];
            }
        }
    }

    /**
     * @param list<string>        $uris
     * @param array<string, true> $visited by locator, the URIs whose dependencies are already read, so a cycle ends. Different URIs can share a tag.
     *
     * @return list<string>
     */
    private function tags(array $uris, array &$visited): array
    {
        $tags = [];
        foreach ($uris as $uri) {
            $dependency = new Uri($uri);
            $tags[] = ($this->uriTag)($dependency);
            $id = $this->identityFactory->locator($dependency);
            if (isset($visited[$id])) {
                continue;
            }

            $visited[$id] = true;
            $tags = [...$tags, ...$this->dependenciesOf($uri, $id, $visited)];
        }

        return $tags;
    }

    /**
     * What a resource being stored gives from the response it returned; otherwise the keys of the URI's stored entry, or without one,
     * what its #[DependsOn] and #[Embed] name from its query.
     *
     * @param array<string, true> $visited
     *
     * @return list<string>
     */
    private function dependenciesOf(string $uri, string $id, array &$visited): array
    {
        $inProgress = $this->inProgress[$id] ?? null;
        if (is_array($inProgress)) {
            return $this->dependenciesOfReturned($inProgress, $visited);
        }

        try {
            $ro = $this->resource->newInstance($uri);
        } catch (ResourceNotFoundException | SchemeException) {
            return [];
        }

        $state = $this->storage->get($ro->uri);
        if ($state instanceof ResourceState) {
            return TagSet::ofHeaders($state->headers)->toArray();
        }

        return $this->dependenciesFromQuery($ro, $id, $visited);
    }

    /**
     * What the #[DependsOn] and #[Embed] of a URI that is not stored name from its query; while the URI is run, a declaration
     * that names nothing from the query is left out.
     *
     * @param array<string, true> $visited
     *
     * @return list<string>
     */
    private function dependenciesFromQuery(ResourceObject $ro, string $id, array &$visited): array
    {
        if (! method_exists($ro, 'onGet')) {
            return [];
        }

        $onGet = $this->onGet[$ro::class] ??= $this->declarations($ro);
        $expanded = $this->expanded($ro, $onGet);
        if (! in_array([], $expanded, true) || ($this->inProgress[$id] ?? null) === true) {
            return $this->tags([...array_merge(...$expanded), ...$this->embedded($ro)], $visited);
        }

        return $this->dependenciesFromBody($ro, $id, $visited);
    }

    /**
     * A declaration that names nothing from the query needs the body: the keys of its stored donut are read, as a donut answers
     * without running onGet() and renders what it embeds again; without one, the URI is run, and stored when it is #[Cacheable].
     * When the run does not store it, what its body names and the keys of its response are read.
     *
     * @param array<string, true> $visited
     *
     * @return list<string>
     */
    private function dependenciesFromBody(ResourceObject $ro, string $id, array &$visited): array
    {
        $donut = $this->storage->getDonut($ro->uri);
        if ($donut instanceof ResourceDonut) {
            return [...$donut->getStorageTags(), ...$this->tags($this->embedded($ro), $visited)];
        }

        $ran = $this->ran[$id] ??= $this->run($id, (string) $ro->uri);
        $state = $this->storage->get($ran->uri);
        if ($state instanceof ResourceState) {
            return TagSet::ofHeaders($state->headers)->toArray();
        }

        return $this->dependenciesOfReturned($this->returned($ran), $visited);
    }

    /** @return Returned $ro, the keys of its response and the URIs its #[DependsOn] and #[Embed] name */
    private function returned(ResourceObject $ro): array
    {
        $keys = TagSet::ofHeaders($ro->headers)->toArray();
        if (! method_exists($ro, 'onGet')) {
            return ['ro' => $ro, 'keys' => $keys, 'declared' => [], 'embedded' => []];
        }

        $onGet = $this->onGet[$ro::class] ??= $this->declarations($ro);

        return ['ro' => $ro, 'keys' => $keys, 'declared' => $this->fromResult($ro, $onGet), 'embedded' => $this->embedded($ro)];
    }

    /**
     * @param Returned            $returned
     * @param array<string, true> $visited
     *
     * @return list<string>
     */
    private function dependenciesOfReturned(array $returned, array &$visited): array
    {
        return [...$returned['keys'], ...$this->tags([...$returned['declared'], ...$returned['embedded']], $visited)];
    }

    private function run(string $id, string $uri): ResourceObject
    {
        $this->inProgress[$id] = true;
        try {
            return $this->resource->get($uri);
        } finally {
            unset($this->inProgress[$id]);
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
