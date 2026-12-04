<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use Closure;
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
    public string $name;
    public string $snakeName;

    /** @param bool $isBound whether #[ResourceParam] fills it from another resource */
    public function __construct(
        private ReflectionParameter $parameter,
        public bool $isBound = false,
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

    /**
     * @param array<array-key, mixed> $query
     *
     * @return string|null the key that holds a value other than null
     */
    public function valueKey(array $query): string|null
    {
        return $this->key(static fn (string $key): bool => isset($query[$key]));
    }

    /**
     * @param array<array-key, mixed> $query
     *
     * @return string|null the key BEAR.Resource binds it from: one present with null counts when it allows null
     */
    public function bindingKey(array $query): string|null
    {
        $allowsNull = $this->parameter->allowsNull();

        return $this->key(static fn (string $key): bool => isset($query[$key]) || ($allowsNull && array_key_exists($key, $query)));
    }

    /**
     * @param array<array-key, mixed> $query
     *
     * @return string|null the key that is present, whatever it holds
     */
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
