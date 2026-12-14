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
use Koriym\SemanticLogger\LogJson;
use Override;

use function array_filter;
use function in_array;
use function is_array;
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
        return $this->isNotable($log->toArray()) || ($this->sampleRate > 0 && random_int(1, $this->sampleRate) === 1);
    }

    /**
     * @param array<mixed, mixed> $node the document, a scope, its close or an event
     *
     * @psalm-suppress MixedAssignment
     */
    private function isNotable(array $node): bool
    {
        $type = $node['type'] ?? null;
        if (in_array($type, self::MUTATION_SCOPES, true) || $type === DependencyNotReadContext::TYPE || $this->isMissingEffect($type, $node['context'] ?? null)) {
            return true;
        }

        $children = $node['log'] ?? null;
        if (is_array($children) && $this->hasNotableLog($children)) {
            return true;
        }

        $close = $node['close'] ?? null;

        return is_array($close) && $this->isNotable($close);
    }

    /**
     * @param array<mixed, mixed> $children
     *
     * @psalm-suppress MixedAssignment
     */
    private function hasNotableLog(array $children): bool
    {
        $previous = null;
        /** @var array<mixed, mixed> $child */
        foreach (array_filter($children, is_array(...)) as $child) {
            // An invalidate is pre-write cleanup only when the event before it in its scope is the marker
            if ($this->isEvent($child)) {
                $childType = $child['type'] ?? null;
                if ($childType === InvalidateContext::TYPE && $previous !== PreWriteCleanupContext::TYPE) {
                    return true;
                }

                $previous = $childType;
            }

            if ($this->isNotable($child)) {
                return true;
            }
        }

        return false;
    }

    /** @param array<mixed, mixed> $node */
    private function isEvent(array $node): bool
    {
        return ! isset($node['close']) && ! isset($node['log']) && ! isset($node['openId']);
    }

    private function isMissingEffect(mixed $type, mixed $context): bool
    {
        if (! is_array($context)) {
            return false;
        }

        if (($context['saved'] ?? null) === false) {
            return true;
        }

        if (in_array(self::FAILED, [$context['result'] ?? null, $context['roPool'] ?? null, $context['cdn'] ?? null], true)) {
            return true;
        }

        return $type === CacheErrorContext::TYPE && ($context['operation'] ?? null) === 'write';
    }
}
