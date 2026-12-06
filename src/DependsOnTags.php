<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceObject;
use ReflectionClass;

use function array_keys;
use function array_values;
use function is_array;
use function serialize;
use function sprintf;

/**
 * The tag of each URI a resource's #[DependsOn] declarations expand to; a class's declarations are read once
 *
 * @internal
 */
final class DependsOnTags
{
    /** @var array<class-string, list<DependsOn>> */
    private array $onGet = [];

    public function __construct(
        private readonly DependsOnRows $rows,
        private readonly UriTemplates $uriTemplates,
    ) {
    }

    /** @return TagSet|null what onGet() declares; null when it declares nothing */
    public function declared(ResourceObject $ro): TagSet|null
    {
        $onGet = $this->onGet[$ro::class] ??= $this->declarations($ro);

        return $onGet === [] ? null : new TagSet($this->fromResult($ro, $onGet));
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
     * Each declaration expands with the rows it reads and the arguments, which are not on the write path, so they are rebuilt from
     * the request query and the defaults: {@see DependsOnExpansion::tags()}
     *
     * @param list<DependsOn> $declarations
     *
     * @return list<string>
     */
    private function fromResult(ResourceObject $ro, array $declarations): array
    {
        $onGet = OnGetParameters::of($ro);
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

        $source = sprintf('%s onGet()', (string) $ro->uri);
        $expansion = new DependsOnExpansion($this->uriTemplates, $source, is_array($ro->body) ? $ro->body : [], $arguments, $onGet->names(), array_keys($onGet->bound()));
        $tags = [];
        foreach ($declarations as $dependsOn) {
            $tags = [...$tags, ...$expansion->tags($dependsOn, $this->rows->of($ro, $dependsOn->key))];
        }

        return $tags;
    }
}
