<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use function array_keys;
use function strtolower;

final class Header
{
    public const SURROGATE_KEY = 'Surrogate-Key';
    public const ETAG = 'ETag';
    public const CDN_CACHE_CONTROL = 'CDN-Cache-Control';
    public const CACHE_CONTROL = 'Cache-Control';
    public const AGE = 'Age';
    public const LAST_MODIFIED = 'Last-Modified';
    public const SURROGATE_CONTROL = 'Surrogate-Control';
    public const AKAMAI_CACHE_CONTROL = 'Akamai-Cache-Control';
    public const EDGE_CACHE_TAG = 'Edge-Cache-Tag';

    /**
     * RFC 7231 date format for HTTP headers
     *
     * @see https://www.rfc-editor.org/rfc/rfc7231#section-7.1.1.1
     */
    public const RFC7231 = 'D, d M Y H:i:s \G\M\T';
    public const HTTP_IF_NONE_MATCH = 'HTTP_IF_NONE_MATCH';

    /**
     * Find a header's actual key regardless of casing (RFC 7230 §3.2): $ro->headers is a
     * plain PHP array, not an HTTP-aware collection, so an application writing a
     * differently-cased header name would otherwise be invisible to an exact-key lookup.
     *
     * @param array<string, string> $headers
     */
    public static function findKey(array $headers, string $canonical): string|null
    {
        foreach (array_keys($headers) as $name) {
            if (strtolower($name) === strtolower($canonical)) {
                return $name;
            }
        }

        return null;
    }

    /**
     * The key a header is written under: the one it already has, whatever its casing, or the canonical name
     *
     * @param array<string, string> $headers
     */
    public static function keyOf(array $headers, string $canonical): string
    {
        return self::findKey($headers, $canonical) ?? $canonical;
    }
}
