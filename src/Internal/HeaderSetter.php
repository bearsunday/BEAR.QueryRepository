<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal;

use BEAR\QueryRepository\CdnCacheControlHeaderSetterInterface;
use BEAR\QueryRepository\EtagSetterInterface;
use BEAR\QueryRepository\Header;
use BEAR\RepositoryModule\Annotation\HttpCache;
use BEAR\Resource\ResourceObject;

use function array_keys;
use function sprintf;
use function str_contains;
use function strtolower;
use function trim;

/** @internal */
final readonly class HeaderSetter
{
    /** A CDN given one of these ignores Cache-Control (RFC 9213 §2.2) */
    public const array CDN_LIFETIME_HEADERS = [
        Header::CDN_CACHE_CONTROL,
        Header::SURROGATE_CONTROL,
        Header::AKAMAI_CACHE_CONTROL,
    ];

    /** The CDN-facing headers this package's setters write; a custom setter's other headers are not listed */
    public const array CDN_FACING_HEADERS = [
        ...self::CDN_LIFETIME_HEADERS,
        ...self::CDN_KEY_HEADERS,
    ];

    public const array CDN_KEY_HEADERS = [
        Header::SURROGATE_KEY,
        Header::EDGE_CACHE_TAG,
    ];

    /** Makes a browser revalidate rather than guess a lifetime from Last-Modified; a CDN follows its own lifetime */
    private const string REVALIDATE = 'max-age=0';

    public function __construct(
        private EtagSetterInterface $etagSetter,
        private CdnCacheControlHeaderSetterInterface $cdnCacheControlHeaderSetter,
    ) {
    }

    /** Strips as {@see template()} does, then sets the validator and client Cache-Control; an expired entry gets no-store */
    public function entry(ResourceObject $ro, Storability $storability, string|null $cacheControl, HttpCache|null $httpCache): void
    {
        if (! $this->strip($ro, $storability)) {
            $this->setClientHeaders($ro, $cacheControl, null, $httpCache);

            return;
        }

        if ($storability === Storability::Expired) {
            $ro->headers[Header::keyOf($ro->headers, Header::CACHE_CONTROL)] = 'no-store';
        }
    }

    /**
     * Sets a page's CDN lifetime, validator and client Cache-Control. Only a 200 is handed a lifetime: the CDN setters
     * ignore the status code and default to a year.
     *
     * @return TagSet the Surrogate-Key header as composed, before a CDN setter can move it
     */
    public function page(ResourceObject $ro, Storability $storability, int|null $sMaxAge, string|null $declaredCacheControl, int|null $lastModified): TagSet
    {
        $surrogateKeys = TagSet::ofHeaders($ro->headers);
        if ($this->strip($ro, $storability)) {
            return $surrogateKeys;
        }

        $this->shareLifetime($ro, $sMaxAge);
        if ($declaredCacheControl !== null && $ro->code === 200) {
            $ro->headers[Header::keyOf($ro->headers, Header::CACHE_CONTROL)] = $declaredCacheControl;
        }

        $this->setClientHeaders($ro, self::REVALIDATE, $lastModified, null);

        return $surrogateKeys;
    }

    public function template(ResourceObject $ro, Storability $storability): void
    {
        $this->strip($ro, $storability);
    }

    public function maxAge(int|null $seconds): string|null
    {
        return $seconds !== null && $seconds > 0 ? sprintf('max-age=%d', $seconds) : null;
    }

    private function setClientHeaders(ResourceObject $ro, string|null $cacheControl, int|null $lastModified, HttpCache|null $httpCache): void
    {
        ($this->etagSetter)($ro, $lastModified, $httpCache);
        if ($cacheControl !== null) {
            $this->addCacheControl($ro, $cacheControl);
        }
    }

    private function shareLifetime(ResourceObject $ro, int|null $sMaxAge): void
    {
        if ($ro->code === 200) {
            ($this->cdnCacheControlHeaderSetter)($ro, $sMaxAge);
        }
    }

    /** @return bool whether the CDN-facing headers were stripped (unless the response is stored shared) */
    private function strip(ResourceObject $ro, Storability $storability): bool
    {
        if ($storability === Storability::Shared) {
            return false;
        }

        foreach (self::CDN_FACING_HEADERS as $canonical) {
            foreach (array_keys($ro->headers) as $name) {
                if (strtolower($name) === strtolower($canonical)) {
                    unset($ro->headers[$name]);
                }
            }
        }

        return true;
    }

    private function addCacheControl(ResourceObject $ro, string $directive): void
    {
        $name = Header::keyOf($ro->headers, Header::CACHE_CONTROL);
        $declared = trim($ro->headers[$name] ?? '');
        if ($declared === '') {
            $ro->headers[$name] = $directive;

            return;
        }

        if (! str_contains(strtolower($declared), 'max-age')) {
            $ro->headers[$name] .= ', ' . $directive;
        }
    }
}
