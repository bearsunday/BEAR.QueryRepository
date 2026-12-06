<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal;

use BEAR\Resource\AbstractRequest;
use BEAR\Resource\RequestInterface;
use BEAR\Resource\ResourceObject;

use function assert;
use function is_array;

/**
 * Turns a resource body into the value tree the cache stores
 *
 * @internal
 */
final class ResourceBodyEvaluator
{
    public function __invoke(mixed $body): mixed
    {
        if (! is_array($body)) {
            return $body;
        }

        /** @psalm-suppress MixedAssignment $item */
        foreach ($body as &$item) {
            $item = $this->copyForStore($item);
            if (! $item instanceof ResourceObject) {
                continue;
            }

            $item->body = $this($item->body);
        }

        return $body;
    }

    /** Return the item as a copy: `clone` is shallow, so every level needs its own, or the store would rewrite the live response graph */
    private function copyForStore(mixed $item): mixed
    {
        if ($item instanceof RequestInterface) {
            return $this->materialize($item);
        }

        if ($item instanceof ResourceObject) {
            return clone $item;
        }

        return $item;
    }

    /**
     * Materialize an embedded request as a copy the live response graph cannot mutate
     *
     * jsonSerialize() is the only public accessor for AbstractRequest's memoized run; __invoke() would run a
     * non-idempotent child a second time and store a body and view from different runs. A subclass that
     * overrides jsonSerialize() (e.g. BEAR\Async\AsyncRequest) is left as the live request.
     */
    private function materialize(RequestInterface $request): mixed
    {
        if ($request instanceof AbstractRequest) {
            /** @psalm-suppress MixedAssignment $memo - mixed when jsonSerialize() answers something other than the memo */
            $memo = $request->jsonSerialize();

            return $memo instanceof ResourceObject ? clone $memo : $request;
        }

        return $this->asResourceObject($request());
    }

    /** Both accessors are ResourceObject in some bear/resource releases and mixed in others */
    private function asResourceObject(mixed $value): ResourceObject
    {
        assert($value instanceof ResourceObject);

        return $value;
    }
}
