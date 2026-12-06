<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal;

use BEAR\QueryRepository\Header;
use BEAR\QueryRepository\UriTagInterface;
use BEAR\RepositoryModule\Annotation\AppSurrogateKey;
use BEAR\Resource\AbstractUri;
use BEAR\Resource\ResourceObject;

/** @internal */
final readonly class CacheTags
{
    /** @param string|null $appKey null unless AppSurrogateKeyModule binds one */
    public function __construct(
        private UriTagInterface $uriTag,
        private BaseUriTag $baseUriTag,
        private CacheIdentityFactory $identityFactory,
        #[AppSurrogateKey]
        private string|null $appKey = null,
    ) {
    }

    /** @param TagSet|null $declared null reads the Surrogate-Key header */
    public function tags(ResourceObject $ro, TagSet|null $declared = null): TagSet
    {
        return $this->own($ro)->merge($declared ?? TagSet::ofHeaders($ro->headers));
    }

    /** The URI tag, and the base tag that makes the entry reachable by a purge aimed at the bare URI */
    public function own(ResourceObject $ro): TagSet
    {
        return new TagSet([($this->uriTag)($ro->uri), ($this->baseUriTag)($ro)]);
    }

    /** Puts the application's key first in Surrogate-Key, so a CDN that truncates long key lists still reads it */
    public function tagHeader(ResourceObject $ro): void
    {
        $tags = $this->ofEntry(new TagSet())->merge(TagSet::ofHeaders($ro->headers));
        if (! $tags->isEmpty()) {
            $ro->headers[Header::SURROGATE_KEY] = $tags->toHeader();
        }
    }

    /** The URI's own tag plus the group tag shared by its query variants (see BaseUriTag). */
    public function forUri(AbstractUri $uri): TagSet
    {
        $tag = ($this->uriTag)($uri);

        return new TagSet([$tag, $this->identityFactory->groupTag($tag)]);
    }

    public function ofEntry(TagSet $tags): TagSet
    {
        return $this->appKey === null ? $tags : $tags->merge(new TagSet([$this->appKey]));
    }
}
