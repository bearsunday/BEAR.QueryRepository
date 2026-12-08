<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal;

use BEAR\QueryRepository\ResourceDonut;
use BEAR\QueryRepository\ResourceState;
use BEAR\QueryRepository\ResourceStorageInterface;
use BEAR\QueryRepository\UriTagInterface;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\AbstractRequest;
use BEAR\Resource\Annotation\Embed;
use BEAR\Resource\Exception\ResourceNotFoundException;
use BEAR\Resource\Exception\SchemeException;
use BEAR\Resource\ResourceInterface;
use BEAR\Resource\ResourceObject;
use BEAR\Resource\Uri;
use Closure;
use ReflectionClass;
use ReflectionMethod;

use function array_intersect;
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
 * The tag of each URI a resource's #[DependsOn] declarations expand to and each resource its #[ResourceParam] reads, and the tags that URI depends on in turn;
 * a class's declarations are read once
 *
 * @psalm-type Returned = array{ro: ResourceObject, keys: list<string>, declared: list<string>, embedded: list<string>|null}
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
        private readonly ResourceParamSources $resourceParamSources,
    ) {
    }

    /**
     * @return TagSet|null what onGet() declares; null when it declares nothing
     *
     * @throws DependencyNotRead
     */
    public function declared(ResourceObject $ro): TagSet|null
    {
        $onGet = $this->onGet[$ro::class] ??= $this->declarations($ro);
        if ($onGet === [] && $this->resourceParamSources->uris($ro) === []) {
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
     * what its #[DependsOn], #[ResourceParam] and #[Embed] name from its query.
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
     * What the #[DependsOn], #[ResourceParam] and #[Embed] of a URI that is not stored name from its query, and the keys of what its #[ResourceParam] reads.
     * A URI being run cannot give what it names from its body.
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
        $embedded = $this->embedded($ro);
        if (! in_array([], $expanded, true) && $embedded !== null) {
            return [...$this->resourceParamSources->tags($ro)->toArray(), ...$this->tags([...array_merge(...$expanded), ...$this->resourceParamSources->uris($ro), ...$embedded], $visited)];
        }

        if (($this->inProgress[$id] ?? null) === true) {
            throw new DependencyNotRead((string) $ro->uri);
        }

        return $this->dependenciesFromBody($ro, $id, $visited);
    }

    /**
     * A declaration that names nothing from the query, or an embed with a #[ResourceParam] variable, needs the body. A stored donut answers without running onGet()
     * and renders its holes again, so its keys and its holes are read; without one, the URI is run, and stored when it is #[Cacheable].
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
            return [...$donut->getStorageTags(), ...$this->tags($this->embedded($ro, $donut->holes()) ?? throw new DependencyNotRead((string) $ro->uri), $visited)];
        }

        $ran = $this->ran[$id] ??= $this->run($id, (string) $ro->uri);
        $state = $this->storage->get($ran->uri);
        if ($state instanceof ResourceState) {
            return TagSet::ofHeaders($state->headers)->toArray();
        }

        return $this->dependenciesOfReturned($this->returned($ran), $visited);
    }

    /** @return Returned $ro, the keys of its response and the URIs its #[DependsOn], #[ResourceParam] and #[Embed] name */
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
        $embedded = $returned['embedded'] ?? throw new DependencyNotRead((string) $returned['ro']->uri);

        return [...$returned['keys'], ...$this->resourceParamSources->tags($returned['ro'])->toArray(), ...$this->tags([...$returned['declared'], ...$embedded], $visited)];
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

    /**
     * A src with a #[ResourceParam] variable is read from the request the body holds under its rel; a _self keeps none.
     *
     * @param list<string>|null $holes what a stored donut embeds again, read in place of each rel
     *
     * @return list<string>|null the URIs BEAR.Resource embeds from the #[Embed] on onGet(): every _self, and the last under each other rel;
     *                           null when one of them cannot be read
     */
    private function embedded(ResourceObject $ro, array|null $holes = null): array|null
    {
        $onGet = OnGetParameters::of($ro);
        $arguments = $onGet->arguments($ro->uri->query);
        $bound = array_keys($onGet->bound());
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
            if (! $this->isBound($src, $bound)) {
                $uris[] = uri_template($src, $arguments);

                continue;
            }

            $request = $body[$rel] ?? null;
            if (! $request instanceof AbstractRequest) {
                return null;
            }

            $uris[] = $request->toUri();
        }

        return $uris;
    }

    /** @param list<string> $bound */
    private function isBound(string $src, array $bound): bool
    {
        return array_intersect($this->uriTemplates->variables($src), $bound) !== [];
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
     * @return list<string> the URIs the declarations expand to, and each resource a #[ResourceParam] reads
     */
    private function fromResult(ResourceObject $ro, array $declarations): array
    {
        return [...array_merge(...$this->expanded($ro, $declarations)), ...$this->resourceParamSources->uris($ro)];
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
        $expansion = new DependsOnExpansion($this->uriTemplates, $source, is_array($ro->body) ? $ro->body : [], $onGet->arguments($ro->uri->query), $onGet->names(), array_keys($onGet->bound()));

        return array_map(fn (DependsOn $dependsOn): array => $expansion->uris($dependsOn, $this->rows->of($ro, $dependsOn->key)), $declarations);
    }
}
