<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal;

use BEAR\QueryRepository\Exception\CacheStoreException;
use BEAR\QueryRepository\Log\Context\ConditionalRequestContext;
use BEAR\QueryRepository\ResourceStorageInterface;
use BEAR\Resource\AbstractUri;
use BEAR\Sunday\Provide\Transfer\ConditionalResponseInterface;

use function in_array;
use function is_string;

/** @internal */
final class ConditionalRequest
{
    private const array NOT_MODIFIABLE_METHODS = ['GET', 'HEAD'];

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
     * The headers of the entry that validated the last request, taken once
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
     * Logged as its own conditional_request scope; nothing is logged without If-None-Match or for a refused method
     *
     * @param array<array-key, mixed> $server
     */
    public function isNotModified(
        string|null $ifNoneMatch,
        array $server,
        string|null $method = null,
    ): bool {
        return $this->answer($ifNoneMatch, null, $this->requestUri($server), $method);
    }

    /** A validator issued for another URI does not match */
    public function isNotModifiedFor(AbstractUri $uri, string|null $ifNoneMatch, string|null $method = null): bool
    {
        return $this->answer($ifNoneMatch, $uri, (string) $uri, $method);
    }

    /** A 304 skips the resource, so any other method would lose its write; an unknown method is not refused */
    private function answersMethod(string|null $method): bool
    {
        return $method === null || in_array($method, self::NOT_MODIFIABLE_METHODS, true);
    }

    /**
     * An unreadable validator does not match, so a store that is down does not fail the request
     *
     * @param string $asked the URI a failed read is recorded against
     */
    private function answer(string|null $ifNoneMatch, AbstractUri|null $uri, string $asked, string|null $method): bool
    {
        if ($ifNoneMatch === null || ! $this->answersMethod($method)) {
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
     * The request URI, empty when the SAPI array carries none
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
