<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal;

use BEAR\QueryRepository\Internal\NamedParam\NamedParams;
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
        foreach (NamedParams::onGet($ro)->keys as $key) {
            $spelling = $key->spellingIn($query);
            if ($key->isRequired && $spelling !== null) {
                /** @psalm-suppress MixedAssignment */
                $baseQuery[$spelling] = $query[$spelling];
            }
        }

        $baseUri = clone $ro->uri;
        $baseUri->query = $baseQuery;

        return $this->identityFactory->groupTag(($this->uriTag)($baseUri));
    }
}
