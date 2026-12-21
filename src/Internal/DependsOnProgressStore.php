<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal;

use ArrayObject;

use function class_exists;
use function is_int;

/**
 * The DependsOnProgress of what is running: one for each Swoole coroutine, one for the process outside a coroutine
 *
 * A coroutine also sees what its nearest live ancestor has in progress, so a cycle that crosses coroutines ends.
 *
 * @internal
 */
final class DependsOnProgressStore
{
    /** A string, so static analysis needs no ext-swoole */
    private const string SWOOLE_COROUTINE = 'Swoole\Coroutine';

    private readonly DependsOnProgress $ofProcess;

    public function __construct()
    {
        $this->ofProcess = new DependsOnProgress(null);
    }

    /** @psalm-suppress MixedMethodCall, MixedAssignment */
    public function current(): DependsOnProgress
    {
        $coroutine = self::SWOOLE_COROUTINE;
        if (! class_exists($coroutine, false)) {
            return $this->ofProcess; // @codeCoverageIgnore
        }

        $cid = $coroutine::getCid();
        if (! is_int($cid) || $cid <= 0) {
            return $this->ofProcess;
        }

        $context = $coroutine::getContext($cid);
        if (! $context instanceof ArrayObject) {
            return $this->ofProcess; // @codeCoverageIgnore
        }

        $progress = $context[DependsOnProgress::class] ?? null;
        if ($progress instanceof DependsOnProgress) {
            return $progress;
        }

        $progress = new DependsOnProgress($this->ofAncestor($coroutine, $cid));
        $context[DependsOnProgress::class] = $progress;
        $coroutine::defer($progress->end(...));

        return $progress;
    }

    /**
     * @param class-string $coroutine
     *
     * @psalm-suppress MixedMethodCall, MixedAssignment
     */
    private function ofAncestor(string $coroutine, int $cid): DependsOnProgress
    {
        while (true) {
            $cid = $coroutine::getPcid($cid);
            $context = is_int($cid) && $cid > 0 ? $coroutine::getContext($cid) : null;
            if (! is_int($cid) || ! $context instanceof ArrayObject) {
                return $this->ofProcess;
            }

            $progress = $context[DependsOnProgress::class] ?? null;
            if ($progress instanceof DependsOnProgress) {
                return $progress;
            }
        }
    }
}
