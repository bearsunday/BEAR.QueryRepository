<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

/** Marshaller types for the Redis cache adapter */
enum MarshallerType: string
{
    case DEFAULT = 'default';

    case DEFLATE = 'deflate';
}
