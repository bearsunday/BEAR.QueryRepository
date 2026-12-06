<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal;

use BEAR\QueryRepository\UriTagInterface;
use BEAR\Resource\ResourceObject;

use function method_exists;

/** @internal */
final readonly class BaseUriTag
{
    public function __construct(
        private UriTagInterface $uriTag,
        private CacheIdentityFactory $identityFactory,
    ) {
    }

    /** Defaulted parameters are excluded; required parameters retain their supplied query spelling. */
    public function __invoke(ResourceObject $ro): string
    {
        if (! method_exists($ro, 'onGet')) {
            return $this->identityFactory->groupTag(($this->uriTag)($ro->uri));
        }

        $query = $ro->uri->query;
        $baseQuery = [];
        foreach (OnGetParameters::of($ro)->required() as $parameter) {
            $key = $parameter->valueKey($query);
            if ($key !== null) {
                /** @psalm-suppress MixedAssignment */
                $baseQuery[$key] = $query[$key];
            }
        }

        $baseUri = clone $ro->uri;
        $baseUri->query = $baseQuery;

        return $this->identityFactory->groupTag(($this->uriTag)($baseUri));
    }
}
