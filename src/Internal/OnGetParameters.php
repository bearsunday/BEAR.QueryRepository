<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal;

use BEAR\Resource\Annotation\ResourceParam;
use BEAR\Resource\ResourceObject;
use ReflectionException;
use ReflectionMethod;

use function array_map;

/**
 * The parameters of a resource's onGet()
 *
 * @internal
 */
final readonly class OnGetParameters
{
    /**
     * @param list<QueryParameter>         $parameters
     * @param array<string, ResourceParam> $bound
     */
    private function __construct(
        private array $parameters,
        private array $bound,
    ) {
    }

    /** @throws ReflectionException When the resource has no onGet(). */
    public static function of(ResourceObject $ro): self
    {
        $onGet = new ReflectionMethod($ro, 'onGet');
        $bound = [];
        foreach ($onGet->getAttributes(ResourceParam::class) as $attribute) {
            $resourceParam = $attribute->newInstance();
            $bound[$resourceParam->param] = $resourceParam;
        }

        $parameters = [];
        foreach ($onGet->getParameters() as $parameter) {
            $attribute = $parameter->getAttributes(ResourceParam::class)[0] ?? null;
            if ($attribute !== null && ! isset($bound[$parameter->name])) {
                $bound[$parameter->name] = $attribute->newInstance();
            }

            $parameters[] = new QueryParameter($parameter, isset($bound[$parameter->name]));
        }

        return new self($parameters, $bound);
    }

    /** @return list<QueryParameter> */
    public function all(): array
    {
        return $this->parameters;
    }

    /** @return list<QueryParameter> those without a default value */
    public function required(): array
    {
        $required = [];
        foreach ($this->parameters as $parameter) {
            if (! $parameter->hasDefault()) {
                $required[] = $parameter;
            }
        }

        return $required;
    }

    /**
     * @param array<array-key, mixed> $query
     *
     * @return bool whether the query lacks a parameter without a default that BEAR.Resource reads from it, so a request with it throws
     */
    public function lacksRequired(array $query): bool
    {
        foreach ($this->required() as $parameter) {
            if ($parameter->isFromQuery() && $parameter->presentKey($query) === null) {
                return true;
            }
        }

        return false;
    }

    /** @return bool whether a parameter takes its value from the request, such as a cookie */
    public function readsWebContext(): bool
    {
        foreach ($this->parameters as $parameter) {
            if ($parameter->readsWebContext()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<array-key, mixed> $query
     *
     * @return array<string, mixed> the arguments read back from the query, or else the defaults
     */
    public function arguments(array $query): array
    {
        $arguments = [];
        foreach ($this->parameters as $parameter) {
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

    /** @return list<string> */
    public function names(): array
    {
        return array_map(static fn (QueryParameter $parameter): string => $parameter->name, $this->parameters);
    }

    /** @return array<string, ResourceParam> the #[ResourceParam] declarations, by the parameter each names */
    public function bound(): array
    {
        return $this->bound;
    }
}
