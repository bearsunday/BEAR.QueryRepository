<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal;

use ArrayObject;
use WeakMap;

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

    private DependsOnProgress $ofProcess;

    /** @var WeakMap<object, DependsOnProgress> by coroutine context; kept here, so an imported application in the same coroutine has its own */
    private WeakMap $ofCoroutine;

    public function __construct()
    {
        $this->reset();
    }

    /** @return array{} nothing in progress is carried into a serialized application */
    public function __serialize(): array
    {
        return [];
    }

    /** @param array<array-key, mixed> $data */
    public function __unserialize(array $data): void
    {
        unset($data);
        $this->reset();
    }

    private function reset(): void
    {
        $this->ofProcess = new DependsOnProgress(null);
        /** @var WeakMap<object, DependsOnProgress> $ofCoroutine */
        $ofCoroutine = new WeakMap();
        $this->ofCoroutine = $ofCoroutine;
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

        $progress = $this->ofCoroutine[$context] ?? null;
        if ($progress instanceof DependsOnProgress) {
            return $progress;
        }

        $progress = new DependsOnProgress($this->ofAncestor($coroutine, $cid));
        $this->ofCoroutine[$context] = $progress;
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

            $progress = $this->ofCoroutine[$context] ?? null;
            if ($progress instanceof DependsOnProgress) {
                return $progress;
            }
        }
    }
}
