<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Log;

use BEAR\QueryRepository\Log\Context\CacheErrorContext;
use BEAR\QueryRepository\Log\Context\CommandContext;
use BEAR\QueryRepository\Log\Context\InvalidateContext;
use BEAR\QueryRepository\Log\Context\ManualInvalidateContext;
use BEAR\QueryRepository\Log\Context\ManualPurgeContext;
use BEAR\QueryRepository\Log\Context\ManualStoreContext;
use BEAR\QueryRepository\Log\Context\PreWriteCleanupContext;
use Koriym\SemanticLogger\CloseEntry;
use Koriym\SemanticLogger\LogJson;
use Koriym\SemanticLogger\OpenEntry;
use Override;

use function in_array;
use function random_int;

/**
 * Keeps the sessions nothing else reports: a mutation, an effect that did not happen, and a sample
 *
 *  - mutation: a `command` or `manual_*` scope, or an `invalidate` that is not pre-write cleanup
 *  - effect that did not happen: `saved: false`, a `result`/`roPool`/`cdn` of `failed`,
 *    `cache_error{operation: write}`
 *
 * A failed read (`cache_error{operation: read}`) and a `put_skipped` on its own are dropped.
 */
final class KeepMutationsAndFailures implements RetentionPolicyInterface
{
    private const MUTATION_SCOPES = [CommandContext::TYPE, ManualStoreContext::TYPE, ManualPurgeContext::TYPE, ManualInvalidateContext::TYPE];
    private const FAILED = 'failed';

    /** @param int $sampleRate keep 1 session in N regardless of content; 0 disables sampling */
    public function __construct(private int $sampleRate = 0)
    {
    }

    #[Override]
    public function keeps(LogJson $log): bool
    {
        return $this->isNotable($log) || ($this->sampleRate > 0 && random_int(1, $this->sampleRate) === 1);
    }

    private function isNotable(LogJson $log): bool
    {
        $lastEventOf = [];
        foreach ($log->records as $record) {
            if ($record instanceof OpenEntry && in_array($record->type, self::MUTATION_SCOPES, true)) {
                return true;
            }

            if ($this->isMissingEffect($record->type, $record->context)) {
                return true;
            }

            if ($record instanceof OpenEntry || $record instanceof CloseEntry) {
                continue;
            }

            // An invalidate is pre-write cleanup only when the event before it in its scope is the marker
            $scope = (string) $record->openId;
            if ($record->type === InvalidateContext::TYPE && ($lastEventOf[$scope] ?? null) !== PreWriteCleanupContext::TYPE) {
                return true;
            }

            $lastEventOf[$scope] = $record->type;
        }

        return false;
    }

    /** @param array<string, mixed> $context */
    private function isMissingEffect(string $type, array $context): bool
    {
        if (($context['saved'] ?? null) === false) {
            return true;
        }

        if (in_array(self::FAILED, [$context['result'] ?? null, $context['roPool'] ?? null, $context['cdn'] ?? null], true)) {
            return true;
        }

        return $type === CacheErrorContext::TYPE && ($context['operation'] ?? null) === 'write';
    }
}
