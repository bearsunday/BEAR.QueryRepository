<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal;

use BEAR\Resource\AbstractRequest;
use BEAR\Resource\ResourceInterface;
use BEAR\Resource\ResourceObject;
use Override;

use function array_values;
use function assert;

/**
 * A page stored as the body it returned, rendered again with its embedded requests put back
 *
 * @internal
 */
final readonly class DonutBody implements DonutCompositionInterface
{
    /**
     * @param array<array-key, mixed>  $body    each embedded request null
     * @param array<array-key, string> $embeds  toUri() of each request embedded in the body, by its key
     * @param array<string, string>    $headers
     */
    public function __construct(
        private array $body,
        private array $embeds,
        private array $headers,
        private int $code,
    ) {
    }

    /** The code is set again in case the renderer changed it */
    #[Override]
    public function recompose(ResourceInterface $resource, ResourceObject $ro, Dependencies $dependencies): void
    {
        $body = $this->body;
        $requests = [];
        foreach ($this->embeds as $key => $reference) {
            $request = $resource->uri($reference);
            assert($request instanceof AbstractRequest);
            $requests[] = $body[$key] = $request;
        }

        $ro->body = $body;
        $ro->headers = $this->headers;
        $ro->code = $this->code;
        $ro->view = null;
        $ro->toString();
        foreach ($requests as $request) {
            // After rendering: nested embeds have run by now
            $dependencies->hole(DonutRequest::resultOf($request));
        }

        $ro->code = $this->code;
    }

    /** {@inheritDoc} */
    #[Override]
    public function holes(): array
    {
        return array_values($this->embeds);
    }
}
