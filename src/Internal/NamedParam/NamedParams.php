<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal\NamedParam;

use BEAR\Resource\Annotation\RequestParamInterface;
use BEAR\Resource\Annotation\ResourceParam;
use BEAR\Resource\ResourceObject;
use Ray\InputQuery\Attribute\Input;
use Ray\InputQuery\Attribute\InputFile;
use Ray\WebContextParam\Annotation\AbstractWebContextParam;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;

use function array_fill_keys;
use function array_keys;
use function array_map;
use function array_unique;
use function array_values;
use function class_exists;
use function in_array;

/**
 * How BEAR.Resource reads the parameters of a resource method from a query, classified in the order of its NamedParamMetas
 *
 * @internal
 */
final readonly class NamedParams
{
    private const RESOURCE_PARAM = 'AssistedResourceParam';
    private const WEB_CONTEXT_PARAM = 'AssistedWebContextParam';
    private const INPUT_PARAM = 'InputParam';
    private const INPUT_FORMS_PARAM = 'InputFormsParam';
    private const INPUT_FORM_PARAM = 'InputFormParam';
    private const CLASS_PARAM = 'ClassParam';
    private const OPTIONAL_PARAM = 'OptionalParam';
    private const REQUIRED_PARAM = 'RequiredParam';

    /** @var array<string, string> by parameter, the short name of the BEAR.Resource class that reads it */
    public array $kinds;

    /** @var list<QueryKey> */
    public array $keys;

    /** @var array<string, ResourceParam> by the parameter each names */
    public array $resourceParams;

    private function __construct(ReflectionMethod $method)
    {
        $resourceParams = [];
        foreach ($method->getAttributes(ResourceParam::class) as $attribute) {
            $resourceParam = $attribute->newInstance();
            $resourceParams[$resourceParam->param] = $resourceParam;
        }

        $kinds = array_fill_keys(array_keys($resourceParams), self::RESOURCE_PARAM);
        $valueKinds = $parameters = [];
        foreach ($method->getParameters() as $parameter) {
            if (isset($kinds[$parameter->name])) {
                continue;
            }

            $parameters[$parameter->name] = $parameter;
            $resourceParam = $this->resourceParam($parameter);
            if ($resourceParam !== null) {
                $resourceParams[$parameter->name] = $resourceParam;
                $kinds[$parameter->name] = self::RESOURCE_PARAM;

                continue;
            }

            $kind = $this->requestKind($parameter);
            if ($kind === null) {
                $valueKinds[$parameter->name] = $this->valueKind($parameter);

                continue;
            }

            $kinds[$parameter->name] = $kind;
        }

        $this->kinds = $kinds + $valueKinds;
        $this->resourceParams = $resourceParams;
        $keys = [];
        foreach ($this->kinds as $name => $kind) {
            $parameter = $parameters[$name] ?? null;
            if ($parameter !== null) {
                $keys = [...$keys, ...$this->keysOf($kind, $parameter)];
            }
        }

        $this->keys = $keys;
    }

    public static function of(ReflectionMethod $method): self
    {
        return new self($method);
    }

    public static function onGet(ResourceObject $ro): self
    {
        return new self(new ReflectionMethod($ro, 'onGet'));
    }

    /**
     * @param array<array-key, mixed> $query
     *
     * @return list<string> the required arguments the query lacks
     */
    public function lacking(array $query): array
    {
        $lacking = [];
        foreach ($this->keys as $key) {
            if ($key->isRequired && $key->spellingIn($query) === null) {
                $lacking[] = $key->name;
            }
        }

        return $lacking;
    }

    /**
     * @param array<array-key, mixed> $query
     *
     * @return array<string, mixed> the arguments read from the query, or else their defaults
     */
    public function arguments(array $query): array
    {
        $arguments = [];
        foreach ($this->keys as $key) {
            $arguments += $key->argument($query);
        }

        return $arguments;
    }

    /** @return list<string> the parameter names, and the names an #[Input] parameter reads */
    public function names(): array
    {
        return array_values(array_unique([...array_keys($this->kinds), ...array_map(static fn (QueryKey $key): string => $key->name, $this->keys)]));
    }

    /** @return bool whether a parameter takes its value from the request, such as a cookie */
    public function readsWebContext(): bool
    {
        return in_array(self::WEB_CONTEXT_PARAM, $this->kinds, true);
    }

    private function resourceParam(ReflectionParameter $parameter): ResourceParam|null
    {
        $resourceParam = ($parameter->getAttributes(RequestParamInterface::class, ReflectionAttribute::IS_INSTANCEOF)[0] ?? null)?->newInstance();

        return $resourceParam instanceof ResourceParam ? $resourceParam : null;
    }

    /** @return string|null null for a parameter read as a value */
    private function requestKind(ReflectionParameter $parameter): string|null
    {
        if ($parameter->getAttributes(AbstractWebContextParam::class, ReflectionAttribute::IS_INSTANCEOF) !== []) {
            return self::WEB_CONTEXT_PARAM;
        }

        if ($parameter->getAttributes(Input::class) !== []) {
            return self::INPUT_PARAM;
        }

        if ($parameter->getAttributes(InputFile::class) === []) {
            return null;
        }

        $type = $parameter->getType();

        return $type instanceof ReflectionNamedType && $type->isBuiltin() && $type->getName() === 'array' ? self::INPUT_FORMS_PARAM : self::INPUT_FORM_PARAM;
    }

    private function valueKind(ReflectionParameter $parameter): string
    {
        $type = $parameter->getType();
        if ($type instanceof ReflectionNamedType && ! $type->isBuiltin()) {
            return self::CLASS_PARAM;
        }

        return $parameter->isDefaultValueAvailable() ? self::OPTIONAL_PARAM : self::REQUIRED_PARAM;
    }

    /** @return list<QueryKey> */
    private function keysOf(string $kind, ReflectionParameter $parameter): array
    {
        return match ($kind) {
            self::INPUT_PARAM => $this->inputKeys($parameter),
            self::CLASS_PARAM => [QueryKey::classParam($parameter)],
            self::OPTIONAL_PARAM => [QueryKey::optionalParam($parameter)],
            self::REQUIRED_PARAM => [QueryKey::requiredParam($parameter)],
            default => [],
        };
    }

    /** @return list<QueryKey> its own key, or for a class, the keys of the scalar #[Input] fields Ray.InputQuery fills it with; a nested #[Input] is not read */
    private function inputKeys(ReflectionParameter $parameter): array
    {
        $type = $parameter->getType();
        if (! $type instanceof ReflectionNamedType || $type->isBuiltin()) {
            return [QueryKey::inputParam($parameter)];
        }

        $class = $type->getName();
        if (! class_exists($class)) {
            return [];
        }

        $keys = [];
        foreach ((new ReflectionClass($class))->getConstructor()?->getParameters() ?? [] as $field) {
            $fieldType = $field->getType();
            if ($field->getAttributes(Input::class) !== [] && $fieldType instanceof ReflectionNamedType && $fieldType->isBuiltin() && $fieldType->getName() !== 'array') {
                $keys[] = QueryKey::inputField($field);
            }
        }

        return $keys;
    }
}
