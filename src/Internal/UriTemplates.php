<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal;

use Stringable;

use function array_is_list;
use function array_unique;
use function array_values;
use function explode;
use function in_array;
use function is_array;
use function preg_match_all;
use function preg_replace;
use function str_ends_with;
use function strpos;
use function substr;
use function uri_template;

use const PREG_OFFSET_CAPTURE;
use const PREG_SET_ORDER;

/**
 * RFC 6570 URI template variable parsing and expansion shared by #[DependsOn], #[Purge] and #[Refresh]
 *
 * @internal
 */
final readonly class UriTemplates
{
    private const string EXPRESSION = '/\{([+#.\/;?&]?)([^}]+)\}/';
    private const string MODIFIER = '/(\*|:\d+)$/';

    /** The operators whose expression, without a value, leaves the literal text around it in place */
    private const array PREFIXLESS_OPERATORS = ['', '+'];

    /**
     * @param array<array-key, mixed> $values
     *
     * @return list<string> each URI the template expands to
     */
    public function uris(string $template, array $values): array
    {
        $uris = [];
        foreach ($this->variableSets($template, $values) as $variables) {
            $uri = $this->uri($template, $variables);
            if ($uri !== null) {
                $uris[] = $uri;
            }
        }

        return $uris;
    }

    /**
     * One set per element of each exploded query variable (`{?id*}`), the product when there are several; a null element is skipped
     *
     * @param array<array-key, mixed> $values
     *
     * @return list<array<array-key, mixed>>
     */
    public function variableSets(string $template, array $values): array
    {
        $sets = [$values];
        foreach ($this->explodedQueryNames($template) as $name) {
            if (! isset($values[$name]) || ! is_array($values[$name]) || ! array_is_list($values[$name])) {
                continue;
            }

            $expanded = [];
            foreach ($sets as $set) {
                /** @psalm-suppress MixedAssignment */
                foreach ($values[$name] as $value) {
                    if ($value !== null) {
                        $expanded[] = [$name => $value] + $set;
                    }
                }
            }

            $sets = $expanded;
        }

        return $sets;
    }

    /**
     * @param array<array-key, mixed> $values scalars, Stringable or null: {@see DependsOnExpansion}
     *
     * @return string|null null when a variable is null
     */
    private function uri(string $template, array $values): string|null
    {
        $variables = [];
        foreach ($this->variables($template) as $variable) {
            /** @var scalar|Stringable|null $value */
            $value = $values[$variable];
            if ($value === null) {
                return null;
            }

            $variables[$variable] = $value instanceof Stringable ? (string) $value : $value;
        }

        return uri_template($template, $variables);
    }

    /** @return list<string> */
    public function variables(string $template): array
    {
        preg_match_all(self::EXPRESSION, $template, $matches);
        $variables = [];
        foreach ($matches[2] as $expression) {
            foreach (explode(',', $expression) as $spec) {
                $variables[] = (string) preg_replace(self::MODIFIER, '', $spec);
            }
        }

        return $variables;
    }

    /**
     * The variables without a value in `{x}` and `{+x}`, which expand to an empty string between the literal text
     *
     * @param array<array-key, mixed> $values
     *
     * @return list<string>
     */
    public function unbound(string $template, array $values): array
    {
        preg_match_all(self::EXPRESSION, $template, $matches, PREG_SET_ORDER);
        $unbound = [];
        foreach ($matches as [, $operator, $expression]) {
            if (! in_array($operator, self::PREFIXLESS_OPERATORS, true)) {
                continue;
            }

            foreach (explode(',', $expression) as $spec) {
                $variable = (string) preg_replace(self::MODIFIER, '', $spec);
                if (! isset($values[$variable])) {
                    $unbound[] = $variable;
                }
            }
        }

        return array_values(array_unique($unbound));
    }

    /** @return list<string> the exploded query variables (`{?id*}`, `?id={ids*}`) */
    public function explodedQueryNames(string $template): array
    {
        preg_match_all(self::EXPRESSION, $template, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $queryStart = strpos($template, '?');
        $names = [];
        foreach ($matches as $match) {
            $operator = $match[1][0];
            $inQuery = $operator === '?' || $operator === '&' || ($operator === '' && $queryStart !== false && $match[0][1] > $queryStart);
            if (! $inQuery) {
                continue;
            }

            foreach (explode(',', $match[2][0]) as $varSpec) {
                if (str_ends_with($varSpec, '*')) {
                    $names[] = substr($varSpec, 0, -1);
                }
            }
        }

        return array_values(array_unique($names));
    }
}
