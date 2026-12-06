<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\QueryRepository\Internal\ResourceBodyEvaluator;
use BEAR\RepositoryModule\Annotation\HttpCache;
use BEAR\Resource\ResourceObject;
use Override;

use function array_map;
use function assert;
use function crc32;
use function gmdate;
use function is_array;
use function is_string;
use function serialize;
use function time;

final readonly class EtagSetter implements EtagSetterInterface
{
    public function __construct(
        private ResourceBodyEvaluator $evaluateBody,
    ) {
    }

    /** {@inheritDoc} */
    #[Override]
    public function __invoke(ResourceObject $ro, int|null $time = null, HttpCache|null $httpCache = null)
    {
        $time ??= time();
        if ($ro->code !== 200) {
            return;
        }

        $etag =  $this->getEtag($ro, $httpCache);
        $ro->headers[Header::ETAG] = '"' . $etag . '"';
        $ro->headers[Header::LAST_MODIFIED] = gmdate(Header::RFC7231, $time);
    }

    public function getEtagByPartialBody(HttpCache $httpCache, ResourceObject $ro): string
    {
        $etag = '';
        assert(is_array($ro->body));
        foreach ($httpCache->etag as $bodyEtag) {
            if (isset($ro->body[$bodyEtag]) && is_string($ro->body[$bodyEtag])) {
                $etag .= $ro->body[$bodyEtag];
            }
        }

        return $etag;
    }

    /** The rendered view, or the body when nothing rendered: a tag over a null view would be constant */
    public function getEtagByEntireView(ResourceObject $ro): string
    {
        // Embedded requests refuse to serialize; the evaluator materializes copies of the runs
        return $ro::class . serialize($ro->view ?? $this->state(($this->evaluateBody)($ro->body)));
    }

    /** An embedded child counts by its view or else its body, not its headers (they carry the build time) */
    private function state(mixed $body): mixed
    {
        if ($body instanceof ResourceObject) {
            return (object) [$body::class, $body->code, $body->view ?? $this->state($body->body)];
        }

        return is_array($body) ? array_map($this->state(...), $body) : $body;
    }

    /** crc32-encoded ETag */
    private function getEtag(ResourceObject $ro, HttpCache|null $httpCache = null): string
    {
        $etag = $httpCache instanceof HttpCache && $httpCache->etag ? $this->getEtagByPartialBody($httpCache, $ro) : $this->getEtagByEntireView($ro);

        return (string) crc32($ro::class . $etag . (string) $ro->uri);
    }
}
