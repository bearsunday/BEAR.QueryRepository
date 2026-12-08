<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal\NamedParam;

use ReflectionNamedType;
use ReflectionParameter;

use function array_key_exists;
use function ltrim;
use function preg_replace;
use function strtolower;

/**
 * A query key BEAR.Resource reads an argument from: its name, or else the snake_case spelling (`user_id` for `$userId`) where BEAR.Resource reads that too
 *
 * @internal
 */
final readonly class QueryKey
{
    private const UPPER_CASE = '/[A-Z]/';

    /** $name where BEAR.Resource reads no other spelling */
    public string $snakeName;

    /** @param bool $takesNull whether a null under the key is passed as the argument; otherwise it counts as absent */
    private function __construct(
        public string $name,
        bool $readsSnakeCase,
        public bool $isRequired,
        private mixed $default,
        private bool $takesNull,
    ) {
        $this->snakeName = $readsSnakeCase ? ltrim(strtolower((string) preg_replace(self::UPPER_CASE, '_\0', $name)), '_') : $name;
    }

    /** A parameter BEAR.Resource reads with RequiredParam */
    public static function requiredParam(ReflectionParameter $parameter): self
    {
        return new self($parameter->name, true, true, null, $parameter->allowsNull());
    }

    /** A parameter BEAR.Resource reads with OptionalParam */
    public static function optionalParam(ReflectionParameter $parameter): self
    {
        return new self($parameter->name, true, false, $parameter->getDefaultValue(), false);
    }

    /** A parameter BEAR.Resource reads with ClassParam */
    public static function classParam(ReflectionParameter $parameter): self
    {
        $hasDefault = $parameter->isDefaultValueAvailable();

        return new self($parameter->name, true, ! $hasDefault, $hasDefault ? $parameter->getDefaultValue() : null, false);
    }

    /** An #[Input] parameter whose type is not a class; when the query lacks it, BEAR.Resource passes null whatever its default */
    public static function inputParam(ReflectionParameter $parameter): self
    {
        $type = $parameter->getType();
        $isRequired = ! ($type instanceof ReflectionNamedType && $type->allowsNull()) && ! $parameter->isDefaultValueAvailable();

        return new self($parameter->name, false, $isRequired, null, $parameter->allowsNull());
    }

    /** An #[Input] constructor parameter of the class an #[Input] parameter takes, which Ray.InputQuery fills */
    public static function inputField(ReflectionParameter $field): self
    {
        if ($field->allowsNull()) {
            return new self($field->name, false, false, null, false);
        }

        $hasDefault = $field->isDefaultValueAvailable();

        return new self($field->name, false, ! $hasDefault, $hasDefault ? $field->getDefaultValue() : null, false);
    }

    /**
     * @param array<array-key, mixed> $query
     *
     * @return string|null the spelling the query holds the argument under
     */
    public function spellingIn(array $query): string|null
    {
        foreach ([$this->name, $this->snakeName] as $key) {
            if (isset($query[$key]) || ($this->takesNull && array_key_exists($key, $query))) {
                return $key;
            }
        }

        return null;
    }

    /**
     * @param array<array-key, mixed> $query
     *
     * @return array<string, mixed> the argument read from the query, or else its default; empty when a required one is absent
     */
    public function argument(array $query): array
    {
        $key = $this->spellingIn($query);
        if ($key !== null) {
            return [$this->name => $query[$key]];
        }

        return $this->isRequired ? [] : [$this->name => $this->default];
    }
}
