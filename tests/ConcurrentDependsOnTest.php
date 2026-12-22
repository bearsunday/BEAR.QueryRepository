<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use ArrayObject;
use BEAR\RepositoryModule\Annotation\ResourceObjectPool;
use BEAR\Resource\ResourceInterface;
use BEAR\Resource\Uri;
use FakeVendor\HelloWorld\Resource\App\Transitive\ConcurrentCycleMid;
use FakeVendor\HelloWorld\Resource\App\Transitive\ConcurrentMid;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Ray\Di\AbstractModule;
use Ray\Di\Injector;
use Swoole\Coroutine;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Throwable;

use function array_filter;
use function assert;
use function is_int;
use function restore_error_handler;
use function set_error_handler;
use function Swoole\Coroutine\run;

use const E_USER_DEPRECATED;

/** Swoole coroutines of one process each read their own dependencies */
#[RequiresPhpExtension('swoole')]
class ConcurrentDependsOnTest extends TestCase
{
    private ResourceInterface $resource;
    private QueryRepositoryInterface $repository;

    protected function setUp(): void
    {
        $module = ModuleFactory::getInstance('FakeVendor\HelloWorld');
        $module->override(new class extends AbstractModule {
            protected function configure(): void
            {
                $this->bind(AdapterInterface::class)->annotatedWith(ResourceObjectPool::class)->to(FakeSuspendingPool::class);
            }
        });
        $injector = new Injector($module, __DIR__ . '/tmp');
        $this->resource = $injector->getInstance(ResourceInterface::class);
        $this->repository = $injector->getInstance(QueryRepositoryInterface::class);
    }

    public function testAWriteInvalidatesAResourceWhoseDependencyWasStoredByTwoCoroutinesAtOnce(): void
    {
        $mid = 'app://self/transitive/concurrent-mid';
        $top = 'app://self/transitive/concurrent-top';
        $this->inCoroutine(function () use ($mid, $top): void {
            ConcurrentMid::$cid = 'old';
            $this->atOnce(fn () => $this->resource->get($mid), fn () => $this->resource->get($mid));

            ConcurrentMid::$cid = 'new';
            $this->repository->purge(new Uri($mid));
            $this->resource->get($mid);
            $this->resource->get($top);
            $this->assertNotNull($this->repository->get(new Uri($top)));

            $this->repository->purge(new Uri('app://self/transitive/c?id=new'));
            $this->assertNull($this->repository->get(new Uri($top)));
        });
    }

    public function testCoroutinesThatReadOneDependencyAtOnceAreBothStored(): void
    {
        $top = 'app://self/transitive/concurrent-slow-top';
        $twin = 'app://self/transitive/concurrent-slow-twin';
        $this->inCoroutine(function () use ($top, $twin): void {
            $this->atOnce(fn () => $this->resource->get($top), fn () => $this->resource->get($twin));

            $this->assertNotNull($this->repository->get(new Uri($top)));
            $this->assertNotNull($this->repository->get(new Uri($twin)));
        });
    }

    public function testACycleThatCrossesACoroutineEnds(): void
    {
        $top = 'app://self/transitive/concurrent-cycle-top';
        $this->inCoroutine(function () use ($top): void {
            ConcurrentCycleMid::$runs = 0;
            $this->resource->get($top);

            $this->assertSame(1, ConcurrentCycleMid::$runs);
            $this->assertNotNull($this->repository->get(new Uri($top)));
        });
    }

    /** @param callable(): void $test */
    private function inCoroutine(callable $test): void
    {
        $thrown = null;
        // PHPUnit's handler looks for the test on the call stack, and a coroutine has its own
        set_error_handler(static fn (): bool => true, E_USER_DEPRECATED);
        // Without hooks a coroutine yields at the pool only, so atOnce() decides the order
        Coroutine::set(['hook_flags' => 0]);
        try {
            run(static function () use ($test, &$thrown): void {
                try {
                    $test();
                } catch (Throwable $e) {
                    $thrown = $e;
                }
            });
        } finally {
            restore_error_handler();
        }

        if ($thrown instanceof Throwable) {
            throw $thrown;
        }
    }

    /**
     * Each request runs to its next round trip to the pool in turn
     *
     * @param callable(): mixed ...$requests
     */
    private function atOnce(callable ...$requests): void
    {
        $thrown = null;
        $cids = [];
        foreach ($requests as $request) {
            $cid = Coroutine::create(static function () use ($request, &$thrown): void {
                $context = Coroutine::getContext();
                assert($context instanceof ArrayObject);
                $context[FakeSuspendingPool::class] = true;
                try {
                    $request();
                } catch (Throwable $e) {
                    $thrown = $e;
                }
            });
            assert(is_int($cid));
            $cids[] = $cid;
        }

        while ($cids = array_filter($cids, static fn (int $cid): bool => Coroutine::exists($cid) === true)) {
            foreach ($cids as $cid) {
                Coroutine::resume($cid);
            }
        }

        if ($thrown instanceof Throwable) {
            throw $thrown;
        }
    }
}
