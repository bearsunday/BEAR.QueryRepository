<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\QueryRepository\Internal\DependsOnProgress;
use BEAR\QueryRepository\Internal\DependsOnProgressStore;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine;
use WeakReference;

use function Swoole\Coroutine\run;

class DependsOnProgressTest extends TestCase
{
    public function testWhatALiveAncestorHasInProgressIsReadPastAnEndedOne(): void
    {
        $grandparent = new DependsOnProgress(null);
        $parent = new DependsOnProgress($grandparent);
        $child = new DependsOnProgress($parent);
        $grandparent->inProgress['running'] = true;

        $parent->end();

        $this->assertTrue($child->inProgressOf('running'));
        $this->assertNull($child->inProgressOf('other'));
    }

    public function testAnEndedAncestorIsReleasedByTheNextRead(): void
    {
        $parent = new DependsOnProgress(new DependsOnProgress(null));
        $child = new DependsOnProgress($parent);
        $released = WeakReference::create($parent);
        $parent->end();
        unset($parent);

        $child->inProgressOf('any');

        $this->assertNull($released->get());
    }

    #[RequiresPhpExtension('swoole')]
    public function testTwoApplicationsInOneCoroutineEachHaveTheirOwnProgress(): void
    {
        $host = new DependsOnProgressStore();
        $imported = new DependsOnProgressStore();
        $seenByImported = false;
        $seenByChildOfImported = false;
        run(static function () use ($host, $imported, &$seenByImported, &$seenByChildOfImported): void {
            $host->current()->inProgress['user'] = true;
            $seenByImported = $imported->current()->inProgressOf('user');
            Coroutine::create(static function () use ($imported, &$seenByChildOfImported): void {
                $seenByChildOfImported = $imported->current()->inProgressOf('user');
            });
        });

        $this->assertNull($seenByImported);
        $this->assertNull($seenByChildOfImported);
    }

    #[RequiresPhpExtension('swoole')]
    public function testTheProgressOfACoroutineThatExitedIsReleased(): void
    {
        $store = new DependsOnProgressStore();
        $released = null;
        $stillHeld = null;
        run(static function () use ($store, &$released, &$stillHeld): void {
            $child = 0;
            Coroutine::create(static function () use ($store, &$released, &$child): void {
                $released = WeakReference::create($store->current());
                $child = Coroutine::create(static function () use ($store): void {
                    $progress = $store->current();
                    Coroutine::yield();
                    $progress->inProgressOf('any');
                    Coroutine::yield();
                });
            });
            Coroutine::resume($child); // its starter has exited
            $stillHeld = $released?->get() !== null;
            Coroutine::resume($child);
        });

        $this->assertFalse($stillHeld);
    }
}
