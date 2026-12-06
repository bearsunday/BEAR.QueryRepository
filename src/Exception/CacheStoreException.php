<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Exception;

/** A cache store, CDN purge or recompose failure that the interceptors degrade to a warning; the cause is the previous exception */
final class CacheStoreException extends RuntimeException
{
}
