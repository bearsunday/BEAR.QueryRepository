<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\Resource\AbstractUri;

/**
 * The conditional-request answer, scoped to the requested resource so a validator issued for another URI is not answered 304
 */
interface UriScopedHttpCacheInterface
{
    /** @param array{HTTP_IF_NONE_MATCH?: string, REQUEST_METHOD?: string} $server */
    public function isNotModifiedFor(AbstractUri $uri, array $server): bool;
}
