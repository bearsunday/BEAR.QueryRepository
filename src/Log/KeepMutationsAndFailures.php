<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Log;

use BEAR\QueryRepository\Log\Context\CacheErrorContext;
use BEAR\QueryRepository\Log\Context\CommandContext;
use BEAR\QueryRepository\Log\Context\DependencyNotReadContext;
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
 * Keeps mutations (`command`, `manual_*`, non-cleanup `invalidate`), failed effects, `dependency_not_read` and a sample;
 * failed reads and a lone `put_skipped` are dropped.
 */
final class KeepMutationsAndFailures implements RetentionPolicyInterface
{
    private const array MUTATION_SCOPES = [CommandContext::TYPE, ManualStoreContext::TYPE, ManualPurgeContext::TYPE, ManualInvalidateContext::TYPE];
    private const string FAILED = 'failed';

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

            if ($record->type === DependencyNotReadContext::TYPE || $this->isMissingEffect($record->type, $record->context)) {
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
