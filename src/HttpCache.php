<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\QueryRepository\HttpCacheInterface as DeprecatedHttpCacheInterface;
use BEAR\QueryRepository\Internal\ConditionalRequest;
use BEAR\Resource\AbstractUri;
use BEAR\Sunday\Extension\Transfer\HttpCacheInterface;
use Override;

use function header;
use function header_remove;
use function http_response_code;
use function is_string;

/** @psalm-suppress DeprecatedInterface */
final readonly class HttpCache implements HttpCacheInterface, DeprecatedHttpCacheInterface, UriScopedHttpCacheInterface
{
    public function __construct(
        private ConditionalRequest $conditionalRequest,
    ) {
    }

    /** {@inheritDoc} */
    #[Override]
    public function isNotModified(array $server): bool
    {
        return $this->conditionalRequest->answers($this->method($server))
            && $this->conditionalRequest->isNotModified($server[Header::HTTP_IF_NONE_MATCH] ?? null, $server);
    }

    /** {@inheritDoc} */
    #[Override]
    public function isNotModifiedFor(AbstractUri $uri, array $server): bool
    {
        return $this->conditionalRequest->answers($this->method($server))
            && $this->conditionalRequest->isNotModifiedFor($uri, $server[Header::HTTP_IF_NONE_MATCH] ?? null);
    }

    /** @param array<array-key, mixed> $server */
    private function method(array $server): string|null
    {
        /** @var mixed $method */
        $method = $server['REQUEST_METHOD'] ?? null;

        return is_string($method) ? $method : null;
    }

    /**
     * {@inheritDoc}
     *
     * @return void
     */
    #[Override]
    public function transfer()
    {
        // @codeCoverageIgnoreStart
        // Set then remove Content-Type to turn off PHP's default, which a cache would copy from the 304 onto its stored response
        header('Content-Type: text/plain');
        header_remove('Content-Type');
        foreach ($this->conditionalRequest->notModifiedHeaders() as $label => $value) {
            header("{$label}: {$value}", false);
        }

        http_response_code(304);
        // @codeCoverageIgnoreEnd
    }
}
