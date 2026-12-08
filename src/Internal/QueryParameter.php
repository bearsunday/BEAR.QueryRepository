<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal;

use Closure;
use Ray\InputQuery\Attribute\Input;
use Ray\InputQuery\Attribute\InputFile;
use Ray\WebContextParam\Annotation\AbstractWebContextParam;
use ReflectionAttribute;
use ReflectionParameter;

use function array_key_exists;
use function ltrim;
use function preg_replace;
use function strtolower;

/**
 * A resource method parameter, read from a query under its name or, failing that, the snake_case key BEAR.Resource also binds
 *
 * @internal
 */
final readonly class QueryParameter
{
    /** Attributes with which BEAR.Resource fills a parameter other than with the query value under its name */
    private const FILLED_OTHERWISE = [AbstractWebContextParam::class, Input::class, InputFile::class];

    public string $name;
    public string $snakeName;

    /** @param bool $isBound whether #[ResourceParam] fills it from another resource */
    public function __construct(
        private ReflectionParameter $parameter,
        public bool $isBound,
    ) {
        $this->name = $parameter->name;
        $this->snakeName = ltrim(strtolower((string) preg_replace('/[A-Z]/', '_\0', $parameter->name)), '_');
    }

    public function hasDefault(): bool
    {
        return $this->parameter->isDefaultValueAvailable();
    }

    public function default(): mixed
    {
        return $this->parameter->getDefaultValue();
    }

    /** Whether BEAR.Resource passes it the query value under its name */
    public function isFromQuery(): bool
    {
        if ($this->isBound) {
            return false;
        }

        foreach (self::FILLED_OTHERWISE as $attribute) {
            if ($this->parameter->getAttributes($attribute, ReflectionAttribute::IS_INSTANCEOF) !== []) {
                return false;
            }
        }

        return true;
    }

    /** @param array<array-key, mixed> $query */
    public function valueKey(array $query): string|null
    {
        return $this->key(static fn (string $key): bool => isset($query[$key]));
    }

    /** @param array<array-key, mixed> $query */
    public function bindingKey(array $query): string|null
    {
        $allowsNull = $this->parameter->allowsNull();

        return $this->key(static fn (string $key): bool => isset($query[$key]) || ($allowsNull && array_key_exists($key, $query)));
    }

    /** @param array<array-key, mixed> $query */
    public function presentKey(array $query): string|null
    {
        return $this->key(static fn (string $key): bool => array_key_exists($key, $query));
    }

    /** @param Closure(string): bool $holds */
    private function key(Closure $holds): string|null
    {
        foreach ([$this->name, $this->snakeName] as $key) {
            if ($holds($key)) {
                return $key;
            }
        }

        return null;
    }
}
