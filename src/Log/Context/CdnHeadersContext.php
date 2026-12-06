<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Log\Context;

use JsonSerializable;
use Koriym\SemanticLogger\AbstractContext;
use Override;
use stdClass;

/**
 * Event: the CDN-facing headers a donut write or refresh put on the response.
 *
 * `headers` holds the literal name => value pairs of every CDN-facing header present; `surrogateKeys`
 * is the merged key list from every key header.
 */
final class CdnHeadersContext extends AbstractContext implements JsonSerializable
{
    public const string TYPE = 'cdn_headers';
    public const string SCHEMA_URL = 'https://bearsunday.github.io/BEAR.QueryRepository/schemas/context/cdn_headers.json';

    /**
     * @param array<string, string> $headers
     * @param list<string>          $surrogateKeys
     */
    public function __construct(
        public readonly string $uri,
        public readonly array $headers,
        public readonly array $surrogateKeys,
    ) {
    }

    /**
     * An empty `headers` map must serialize as `{}`, not `[]`.
     *
     * @return array<string, mixed>
     */
    #[Override]
    public function jsonSerialize(): array
    {
        return [
            'uri' => $this->uri,
            'headers' => $this->headers === [] ? new stdClass() : $this->headers,
            'surrogateKeys' => $this->surrogateKeys,
        ];
    }
}
