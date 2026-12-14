<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal;

use BEAR\QueryRepository\Exception\TemplateLacksRequiredParameter;
use BEAR\QueryRepository\Internal\NamedParam\NamedParams;
use BEAR\QueryRepository\ResourceDonut;
use BEAR\QueryRepository\ResourceState;
use BEAR\QueryRepository\ResourceStorageInterface;
use BEAR\QueryRepository\UriTagInterface;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\Code;
use BEAR\Resource\Exception\ResourceNotFoundException;
use BEAR\Resource\Exception\SchemeException;
use BEAR\Resource\ResourceInterface;
use BEAR\Resource\ResourceObject;
use BEAR\Resource\Uri;
use Closure;
use Error;
use Ray\Aop\WeavedInterface;
use ReflectionClass;
use Throwable;

use function array_keys;
use function array_map;
use function array_merge;
use function array_values;
use function implode;
use function in_array;
use function is_array;
use function method_exists;
use function serialize;
use function sprintf;

/**
 * The tag of each URI a resource's #[DependsOn] declarations expand to and each resource its #[ResourceParam] reads, and the tags that URI depends on in turn;
 * a class's declarations are read once
 *
 * @psalm-type Returned = array{ro: ResourceObject, keys: list<string>, declared: list<string>, embedded: list<string>|null}
 * @internal
 */
final class DependsOnTags
{
    private const string EMBED_NOT_NAMED = 'only its onGet() can name what an #[Embed] requests';

    /** @var array<class-string, list<DependsOn>> */
    private array $onGet = [];

    /** @var array<string, Returned|true> by locator, what a resource being stored returned, or true while it is run; neither is run again */
    private array $inProgress = [];

    /** @var array<string, ResourceObject> by locator, what each URI run returned */
    private array $ran = [];
    private int $depth = 0;

    /** @SuppressWarnings("PHPMD.ExcessiveParameterList") */
    public function __construct(
        private readonly DependsOnRows $rows,
        private readonly UriTemplates $uriTemplates,
        private readonly UriTagInterface $uriTag,
        private readonly ResourceInterface $resource,
        private readonly ResourceStorageInterface $storage,
        private readonly CacheIdentityFactory $identityFactory,
        private readonly ResourceParamSources $resourceParamSources,
        private readonly BaseUriTag $baseUriTag,
        private readonly EmbeddedUris $embeddedUris,
        private readonly RequiredParameterCheck $requiredParameterCheck,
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
     * what its #[DependsOn], #[ResourceParam] and #[Embed] name from its query. What a resource whose onGet() reads the web context names
     * depends on each request, so it cannot be read, nor can the declarations of a resource whose constructor throws.
     *
     * @param array<string, true> $visited
     *
     * @return list<string>
     */
    private function dependenciesOf(string $uri, string $id, array &$visited): array
    {
        $inProgress = $this->inProgress[$id] ?? null;
        if (is_array($inProgress)) {
            return [...$this->groupTag($inProgress['ro']), ...$this->dependenciesOfReturned($inProgress, $visited)];
        }

        try {
            $ro = $this->resource->newInstance($uri);
        } catch (ResourceNotFoundException | SchemeException) {
            return [];
        } catch (Error $e) {
            throw $e;
        } catch (Throwable $e) {
            throw DependencyNotRead::thrown($uri, $e);
        }

        if (method_exists($ro, 'onGet') && NamedParams::onGet($ro)->readsWebContext()) {
            throw new DependencyNotRead((string) $ro->uri, 'its onGet() reads the web context');
        }

        // A new instance holds the initial value of its body, which onGet() has not returned
        $ro->body = null;
        $state = $this->storage->get($ro->uri);
        $dependencies = $state instanceof ResourceState ? TagSet::ofStored($state->headers)->toArray() : $this->dependenciesFromQuery($ro, $id, $visited);

        return [...$this->groupTag($ro), ...$dependencies];
    }

    /** @return list<string> the group tag of a URI with a defaulted parameter, which a purge of the URI without that parameter invalidates */
    private function groupTag(ResourceObject $ro): array
    {
        $group = ($this->baseUriTag)($ro);

        return $group === $this->identityFactory->groupTag(($this->uriTag)($ro->uri)) ? [] : [$group];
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
        $embedded = ($this->embeddedUris)($ro);
        if (! in_array([], $expanded, true) && $embedded !== null) {
            return [...$this->resourceParamSources->tags($ro)->toArray(), ...$this->tags([...array_merge(...$expanded), ...$this->resourceParamSources->uris($ro), ...$embedded], $visited)];
        }

        if (($this->inProgress[$id] ?? null) === true) {
            throw new DependencyNotRead((string) $ro->uri, 'it is being run');
        }

        return $this->dependenciesFromBody($ro, $id, $visited);
    }

    /**
     * A declaration that names nothing from the query, or an embed the query cannot name, needs the body. A stored donut answers without running onGet()
     * and renders its holes again, so its keys and its holes are read; without one, the URI is run, and stored when it is #[Cacheable].
     * When the run does not store it, what its body names and the keys of its response are read; a 4xx response names nothing, and a 5xx cannot be read.
     *
     * @param array<string, true> $visited
     *
     * @return list<string>
     */
    private function dependenciesFromBody(ResourceObject $ro, string $id, array &$visited): array
    {
        $donut = $this->storage->getDonut($ro->uri);
        if ($donut instanceof ResourceDonut) {
            return [...$donut->getStorageTags(), ...$this->tags(($this->embeddedUris)($ro, $donut->holes()) ?? throw new DependencyNotRead((string) $ro->uri, self::EMBED_NOT_NAMED), $visited)];
        }

        // RequiredParameterCheck leaves out a template whose keys come with each request
        $lacking = NamedParams::onGet($ro)->lacking($ro->uri->query);
        if ($lacking !== []) {
            throw new DependencyNotRead((string) $ro->uri, sprintf("its query lacks '%s'", implode("', '", $lacking)));
        }

        $ran = $this->ran[$id] ??= $this->run($id, (string) $ro->uri);
        if ($ran->code >= Code::ERROR) {
            throw new DependencyNotRead((string) $ro->uri, sprintf('it answered %d', $ran->code));
        }

        if ($ran->code >= Code::BAD_REQUEST) {
            return [];
        }

        $state = $this->storage->get($ran->uri);
        if ($state instanceof ResourceState) {
            return TagSet::ofStored($state->headers)->toArray();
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

        return ['ro' => $ro, 'keys' => $keys, 'declared' => $this->fromResult($ro, $onGet), 'embedded' => ($this->embeddedUris)($ro)];
    }

    /**
     * @param Returned            $returned
     * @param array<string, true> $visited
     *
     * @return list<string>
     */
    private function dependenciesOfReturned(array $returned, array &$visited): array
    {
        $embedded = $returned['embedded'] ?? throw new DependencyNotRead((string) $returned['ro']->uri, self::EMBED_NOT_NAMED);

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
     * @return list<DependsOn> the declarations on onGet(), including an onGet() the class overrides, each URI and key once
     *
     * @throws TemplateLacksRequiredParameter
     */
    private function declarations(ResourceObject $ro): array
    {
        $declarations = [];
        for ($ref = new ReflectionClass($ro); $ref !== false && $ref->hasMethod('onGet'); $ref = $ref->getParentClass()) {
            // The class Ray.Aop weaves repeats the attributes of the class it extends
            if ($ref->implementsInterface(WeavedInterface::class)) {
                continue;
            }

            $onGet = $ref->getMethod('onGet');
            foreach ($onGet->getAttributes(DependsOn::class) as $attribute) {
                $dependsOn = $attribute->newInstance();
                $id = serialize([$dependsOn->uri, $dependsOn->key]);
                if (! isset($declarations[$id])) {
                    $this->check("{$onGet->class}::{$onGet->name}", $dependsOn);
                    $declarations[$id] = $dependsOn;
                }
            }
        }

        return array_values($declarations);
    }

    /**
     * A target whose constructor throws an exception is not checked; dependenciesOf() leaves the response unstored
     *
     * @throws TemplateLacksRequiredParameter
     */
    private function check(string $method, DependsOn $dependsOn): void
    {
        try {
            ($this->requiredParameterCheck)($method, $dependsOn);
        } catch (TemplateLacksRequiredParameter | Error $e) {
            throw $e;
        } catch (Throwable) {
            return;
        }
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
        $onGet = NamedParams::onGet($ro);
        $source = sprintf('%s onGet()', (string) $ro->uri);
        $expansion = new DependsOnExpansion($this->uriTemplates, $source, is_array($ro->body) ? $ro->body : [], $onGet->arguments($ro->uri->query), $onGet->names(), array_keys($onGet->resourceParams));

        return array_map(fn (DependsOn $dependsOn): array => $expansion->uris($dependsOn, $this->rows->of($ro, $dependsOn->key)), $declarations);
    }
}
