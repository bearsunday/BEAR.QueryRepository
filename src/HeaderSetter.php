<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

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
    /** The headers that give a CDN a lifetime; a CDN given one ignores Cache-Control (RFC 9213 §2.2) */
    public const CDN_LIFETIME_HEADERS = [
        Header::CDN_CACHE_CONTROL,
        Header::SURROGATE_CONTROL,
        Header::AKAMAI_CACHE_CONTROL,
    ];

    /**
     * The CDN-facing headers this package's setters write, lifetime and purge keys. A custom
     * CdnCacheControlHeaderSetterInterface that writes another header name is not among them.
     */
    public const CDN_FACING_HEADERS = [
        ...self::CDN_LIFETIME_HEADERS,
        ...self::CDN_KEY_HEADERS,
    ];

    /** The headers a CDN indexes responses under for key-based purging */
    public const CDN_KEY_HEADERS = [
        Header::SURROGATE_KEY,
        Header::EDGE_CACHE_TAG,
    ];

    /**
     * A write can replace a page at any time, so a browser revalidates it every time instead of reusing it for a
     * lifetime guessed from Last-Modified; a CDN follows its own lifetime
     */
    private const REVALIDATE = 'max-age=0';

    public function __construct(
        private EtagSetterInterface $etagSetter,
        private CdnCacheControlHeaderSetterInterface $cdnCacheControlHeaderSetter,
    ) {
    }

    /**
     * Strip as {@see template()} does, then set a shared value or view entry's validator and, when a directive is
     * given, its client Cache-Control; an expired one gets no-store
     */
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
     * Set a page's CDN lifetime, validator and client Cache-Control, in that order. On a 200 the declared
     * Cache-Control replaces the one set, as HttpCacheInterceptor does; then max-age=0 is added unless the
     * Cache-Control has a max-age.
     *
     * The CDN setters do not read the status code and the Fastly and Akamai defaults are
     * 31_536_000 seconds - a year - so only a 200 is handed a lifetime. The check sits here
     * rather than in the setters so it also covers an application's own
     * CdnCacheControlHeaderSetterInterface.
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

    /** Strip the CDN-facing headers from a response that is not stored */
    public function template(ResourceObject $ro, Storability $storability): void
    {
        $this->strip($ro, $storability);
    }

    /** The max-age directive for a lifetime, none when there is no lifetime to give */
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

    /**
     * Strip the CDN-facing headers unless the response is stored shared; its own private/no-store Cache-Control is
     * left as it is
     *
     * @return bool whether they were stripped
     */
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
        // An #[HttpCache] with only an etag declares an empty Cache-Control
        if ($declared === '') {
            $ro->headers[$name] = $directive;

            return;
        }

        // A lifetime already there stands
        if (! str_contains(strtolower($declared), 'max-age')) {
            $ro->headers[$name] .= ', ' . $directive;
        }
    }
}
