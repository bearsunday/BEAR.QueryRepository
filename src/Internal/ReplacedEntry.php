<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal;

use BEAR\QueryRepository\Log\Context\PreWriteCleanupContext;
use BEAR\QueryRepository\Log\Context\PutSkippedContext;
use BEAR\QueryRepository\ResourceStorageInterface;
use BEAR\QueryRepository\UriTagInterface;
use BEAR\RepositoryModule\Annotation\CacheLog;
use BEAR\Resource\ResourceObject;
use Koriym\SemanticLogger\SemanticLoggerInterface;

/**
 * Drops the entry a write replaces or refuses to replace, and with it whatever embeds it. A write into an empty
 * slot replaces nothing: the other variants of the URI share its tag and must outlive it.
 *
 * @internal
 */
final readonly class ReplacedEntry
{
    public function __construct(
        #[CacheLog]
        private SemanticLoggerInterface $logger,
        private ResourceStorageInterface $storage,
        private UriTagInterface $uriTag,
    ) {
    }

    /** @return bool whether the value or view write may store */
    public function entry(ResourceObject $ro, Storability $storability): bool
    {
        return $this->replace($ro, $storability, $this->storage->get($ro->uri) !== null);
    }

    /** @return bool whether the page or template write may store */
    public function page(ResourceObject $ro, Storability $storability): bool
    {
        return $this->replace($ro, $storability, $this->storage->get($ro->uri) !== null || $this->storage->getDonut($ro->uri) !== null);
    }

    private function replace(ResourceObject $ro, Storability $storability, bool $isOccupied): bool
    {
        if ($isOccupied) {
            $this->logger->event(new PreWriteCleanupContext((string) $ro->uri));
            $this->storage->invalidateTags([($this->uriTag)($ro->uri)]);
        }

        $reason = match ($storability) {
            Storability::Shared => null,
            Storability::Unstorable => 'unstorable',
            Storability::Expired => 'expired',
        };
        if ($reason === null) {
            return true;
        }

        $this->logger->event(new PutSkippedContext((string) $ro->uri, $reason));

        return false;
    }
}
