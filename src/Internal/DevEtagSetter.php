<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal;

use BEAR\QueryRepository\EtagSetterInterface;
use BEAR\QueryRepository\Header;
use BEAR\QueryRepository\UriTagInterface;
use BEAR\RepositoryModule\Annotation\HttpCache;
use BEAR\Resource\ResourceObject;
use Override;

use function gmdate;

/** @internal */
final readonly class DevEtagSetter implements EtagSetterInterface
{
    public function __construct(
        private UriTagInterface $uriTag,
    ) {
    }

    /** {@inheritDoc} */
    #[Override]
    public function __invoke(ResourceObject $ro, int|null $time = null, HttpCache|null $httpCache = null)
    {
        // A validator on a non-200 could answer 304 to an unrelated If-None-Match
        if ($ro->code !== 200) {
            return;
        }

        $uriEtag = ($this->uriTag)($ro->uri);
        // The URI is the ETag, so the stored key is predictable while debugging
        $ro->headers[Header::ETAG] = '"' . $uriEtag . '"';
        $ro->headers[Header::LAST_MODIFIED] = gmdate(Header::RFC7231, 0);
    }
}
