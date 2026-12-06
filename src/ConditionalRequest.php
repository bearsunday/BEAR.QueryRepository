<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\QueryRepository\Exception\CacheStoreException;
use BEAR\QueryRepository\Log\Context\ConditionalRequestContext;
use BEAR\Resource\AbstractUri;
use BEAR\Sunday\Provide\Transfer\ConditionalResponseInterface;

use function is_string;

/** @internal */
final class ConditionalRequest
{
    /** @var array<string, string> the headers of the entry that validated the last request */
    private array $validated = [];

    public function __construct(
        private readonly ResourceStorageInterface $storage,
        private readonly CacheLogScope $log,
        private readonly CacheFailure $failure,
        private readonly ConditionalResponseInterface $conditionalResponse,
    ) {
    }

    /**
     * The headers of the 304 answering the request last found not modified
     *
     * Those of the entry that validated it, taken once.
     *
     * @return array<string, string>
     */
    public function notModifiedHeaders(): array
    {
        $validated = $this->validated;
        $this->validated = [];

        return $this->conditionalResponse->getOutput($validated)->headers;
    }

    private function validate(string $ifNoneMatch, AbstractUri|null $uri): bool
    {
        $this->validated = [];
        $state = $this->storage->validatedEntry($ifNoneMatch, $uri);
        if ($state === null) {
            return false;
        }

        $this->validated = $state->headers;

        return true;
    }

    /**
     * Recorded as its own conditional_request scope: a hit is the 304 decision that no get
     * scope ever shows. No If-None-Match presents nothing, so nothing is recorded.
     *
     * @param array<array-key, mixed> $server
     */
    public function isNotModified(
        string|null $ifNoneMatch,
        array $server,
    ): bool {
        return $this->answer($ifNoneMatch, null, $this->requestUri($server));
    }

    /** A validator issued for another URI is not this representation's, so the request is answered in full. */
    public function isNotModifiedFor(AbstractUri $uri, string|null $ifNoneMatch): bool
    {
        return $this->answer($ifNoneMatch, $uri, (string) $uri);
    }

    /**
     * An unreadable validator does not match: the request is served in full, not failed with a 500 for a store that is down
     *
     * @param string $asked the URI a failed read is recorded against
     */
    private function answer(string|null $ifNoneMatch, AbstractUri|null $uri, string $asked): bool
    {
        if ($ifNoneMatch === null) {
            $this->validated = [];

            return false;
        }

        $failed = null;
        $hit = $this->log->read(new ConditionalRequestContext($ifNoneMatch), 'etag', function () use ($ifNoneMatch, $uri, $asked, &$failed): array {
            try {
                $hit = $this->validate($ifNoneMatch, $uri);
            } catch (CacheStoreException $e) {
                $failed = $this->failure->record($asked, 'read', $e);
                $hit = false;
            }

            return [$hit, $hit];
        });
        if ($failed !== null) {
            $this->failure->warn($failed);
        }

        return $hit;
    }

    /**
     * The request URI when the SAPI array carries one
     *
     * The interface shape names only the validator key, but the real $_SERVER carries the
     * whole request; empty means no URI was resolvable at the transfer boundary.
     *
     * @param array<array-key, mixed> $server
     */
    private function requestUri(array $server): string
    {
        /** @var mixed $uri */
        $uri = $server['REQUEST_URI'] ?? '';

        return is_string($uri) ? $uri : '';
    }
}
