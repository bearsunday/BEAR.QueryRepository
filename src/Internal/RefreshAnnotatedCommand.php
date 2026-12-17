<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal;

use BEAR\QueryRepository\Exception\PurgeNotExpandable;
use BEAR\QueryRepository\Internal\NamedParam\QueryKey;
use BEAR\RepositoryModule\Annotation\Purge;
use BEAR\RepositoryModule\Annotation\Refresh;
use BEAR\Resource\AbstractUri;
use BEAR\Resource\Annotation\Link;
use BEAR\Resource\Exception\UriException;
use BEAR\Resource\ResourceInterface;
use BEAR\Resource\ResourceObject;
use BEAR\Resource\Uri;
use BEAR\Resource\UriFactory;
use Ray\Aop\MethodInvocation;
use ReflectionMethod;

use function array_map;
use function array_unique;
use function array_values;
use function is_array;
use function is_string;
use function method_exists;
use function parse_url;
use function sprintf;
use function str_starts_with;
use function uri_template;

use const PHP_URL_SCHEME;

/** @internal */
final readonly class RefreshAnnotatedCommand
{
    private const string COLLECTION = 'collection';

    public function __construct(
        private ResourceInterface $resource,
        private UriTemplates $uriTemplates,
        private UriFactory $uriFactory,
    ) {
    }

    /**
     * The URIs each #[Purge]/#[Refresh] names, then the #[Link(rel: 'collection')] hrefs of onGet() (purged only)
     *
     * @param MethodInvocation<object> $invocation
     */
    public function declared(MethodInvocation $invocation, ResourceObject $ro): CommandTargets
    {
        /** @var AbstractUri|null $uri a resource object taken from the injector has none */
        $uri = $ro->uri;
        $query = $uri === null ? $this->passedArguments($invocation) : $uri->query;
        $values = (is_array($ro->body) ? $ro->body : []) + $query;
        $purge = [];
        $refresh = [];
        $notExpandable = null;
        foreach ($invocation->getMethod()->getAnnotations() as $annotation) {
            if (! $annotation instanceof Purge && ! $annotation instanceof Refresh) {
                continue;
            }

            $missing = $this->uriTemplates->unbound($annotation->uri, $values);
            if ($missing !== []) {
                $notExpandable ??= $this->notExpandable($invocation, $annotation, $missing);
                continue;
            }

            $uris = array_map(static fn (string $uri): Uri => new Uri($uri), $this->uris($annotation->uri, $values));
            $purge = [...$purge, ...$uris];
            if ($annotation instanceof Refresh) {
                $refresh = [...$refresh, ...$uris];
            }
        }

        $target = $invocation->getThis();
        if ($target instanceof ResourceObject) {
            foreach ($this->collections($target) as $href) {
                $purge = [...$purge, ...$this->resourceUris($this->uris($href, $values))];
            }
        }

        return new CommandTargets($purge, $refresh, $notExpandable);
    }

    /** @param list<Uri> $uris */
    public function refresh(array $uris): void
    {
        foreach ($uris as $uri) {
            $this->resource->get((string) $uri);
        }
    }

    /**
     * @param MethodInvocation<object> $invocation
     *
     * @return array<string, mixed>
     */
    private function passedArguments(MethodInvocation $invocation): array
    {
        $arguments = $invocation->getArguments();
        $query = [];
        foreach ($invocation->getMethod()->getParameters() as $parameter) {
            $position = $parameter->getPosition();
            if (isset($arguments[$position])) {
                $key = QueryKey::requiredParam($parameter);
                $query += [$key->name => $arguments[$position]];
                $query += [$key->snakeName => $arguments[$position]];
            }
        }

        return $query;
    }

    /**
     * @param MethodInvocation<object> $invocation
     * @param list<string>             $missing
     */
    private function notExpandable(MethodInvocation $invocation, Purge|Refresh $annotation, array $missing): PurgeNotExpandable
    {
        $method = $invocation->getMethod();
        $attribute = $annotation instanceof Refresh ? 'Refresh' : 'Purge';

        return new PurgeNotExpandable(
            $method->getDeclaringClass()->getName() . '::' . $method->getName(),
            sprintf("#[%s(uri: '%s')]", $attribute, $annotation->uri),
            $missing,
        );
    }

    /**
     * @param array<array-key, mixed> $values
     *
     * @return list<string>
     */
    private function uris(string $template, array $values): array
    {
        $uris = [];
        foreach ($this->uriTemplates->variableSets($template, $values) as $variables) {
            $uris[] = uri_template($template, $variables);
        }

        return array_values(array_unique($uris));
    }

    /**
     * @param list<string> $uris
     *
     * @return list<Uri>
     */
    private function resourceUris(array $uris): array
    {
        $resourceUris = [];
        foreach ($uris as $uri) {
            if (! is_string(parse_url($uri, PHP_URL_SCHEME)) && ! str_starts_with($uri, '/')) {
                continue;
            }

            try {
                $resourceUris[] = ($this->uriFactory)($uri);
            } catch (UriException) {
                continue;
            }
        }

        return $resourceUris;
    }

    /** @return list<string> */
    private function collections(ResourceObject $ro): array
    {
        if (! method_exists($ro, 'onGet')) {
            return [];
        }

        $hrefs = [];
        foreach ((new ReflectionMethod($ro, 'onGet'))->getAttributes(Link::class) as $attribute) {
            $link = $attribute->newInstance();
            if ($link->rel === self::COLLECTION) {
                $hrefs[$link->href] = $link->href;
            }
        }

        return array_values($hrefs);
    }
}
