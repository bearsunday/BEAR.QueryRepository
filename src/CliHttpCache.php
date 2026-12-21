<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\QueryRepository\Internal\ConditionalRequest;
use BEAR\Resource\AbstractUri;
use BEAR\Sunday\Extension\Transfer\HttpCacheInterface;
use Override;

use function assert;
use function is_string;
use function parse_str;
use function sprintf;
use function str_replace;
use function strtoupper;

use const PHP_EOL;

final readonly class CliHttpCache implements HttpCacheInterface, UriScopedHttpCacheInterface
{
    public function __construct(
        private ConditionalRequest $conditionalRequest,
    ) {
    }

    /** {@inheritDoc} */
    #[Override]
    public function isNotModified(array $server): bool
    {
        return $this->conditionalRequest->answers($this->getMethod($server))
            && $this->conditionalRequest->isNotModified($this->getEtag($server), $server);
    }

    /** {@inheritDoc} */
    #[Override]
    public function isNotModifiedFor(AbstractUri $uri, array $server): bool
    {
        return $this->conditionalRequest->answers($this->getMethod($server))
            && $this->conditionalRequest->isNotModifiedFor($uri, $this->getEtag($server));
    }

    /** {@inheritDoc} */
    #[Override]
    public function transfer()
    {
        $output = '304 Not Modified' . PHP_EOL;
        foreach ($this->conditionalRequest->notModifiedHeaders() as $label => $value) {
            $output .= "{$label}: {$value}" . PHP_EOL;
        }

        echo $output . PHP_EOL;
    }

    /** @return array<string, string> */
    private function getServer(string $query): array
    {
        parse_str($query, $headers);
        $server = [];
        foreach ($headers as $key => $header) {
            assert(is_string($header));
            assert(is_string($key));
            $server[$this->getServerKey($key)] = $header;
        }

        return $server;
    }

    private function getServerKey(string $key): string
    {
        return sprintf('HTTP_%s', strtoupper(str_replace('-', '_', $key)));
    }

    /**
     * The CLI request form (`bootstrap <method> <uri>`) carries the method as its first argument
     *
     * @param array<string, mixed> $server
     */
    private function getMethod(array $server): string|null
    {
        /** @psalm-suppress MixedAssignment */
        $method = $server['argv'][1] ?? $server['REQUEST_METHOD'] ?? null; /* @phpstan-ignore-line */

        return is_string($method) ? strtoupper($method) : null;
    }

    /** @param array<string, mixed> $server */
    private function getEtag(array $server): string|null
    {
        /** @psalm-suppress MixedAssignment */
        $arg3 = $server['argv'][3] ?? ''; /* @phpstan-ignore-line */
        assert(is_string($arg3));
        $hasRequestHeaderInCli = isset($server['argc']) && $server['argc'] === 4 && $arg3;
        if ($hasRequestHeaderInCli) {
            /** @psalm-suppress MixedArrayAccess */
            $server = $this->getServer($arg3);
        }

        if (isset($server[Header::HTTP_IF_NONE_MATCH]) && is_string($server[Header::HTTP_IF_NONE_MATCH])) {
            return $server[Header::HTTP_IF_NONE_MATCH];
        }

        return null;
    }
}
