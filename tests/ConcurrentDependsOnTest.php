<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\RepositoryModule\Annotation\ResourceObjectPool;
use BEAR\Resource\ResourceInterface;
use BEAR\Resource\Uri;
use FakeVendor\HelloWorld\Resource\App\Transitive\ConcurrentMid;
use Fiber;
use PHPUnit\Framework\TestCase;
use Ray\Di\AbstractModule;
use Ray\Di\Injector;
use Ray\Di\Scope;
use Symfony\Component\Cache\Adapter\AdapterInterface;

use function array_filter;

/** Requests served at the same time in one process each read their own dependencies */
class ConcurrentDependsOnTest extends TestCase
{
    public function testAWriteInvalidatesAResourceWhoseDependencyWasStoredByTwoRequestsAtOnce(): void
    {
        $module = ModuleFactory::getInstance('FakeVendor\HelloWorld');
        $module->override(new class extends AbstractModule {
            protected function configure(): void
            {
                $this->bind(AdapterInterface::class)->annotatedWith(ResourceObjectPool::class)->to(FakeSuspendingPool::class);
                $this->bind(RequestStateInterface::class)->to(FakeFiberRequestState::class)->in(Scope::SINGLETON);
            }
        });
        $injector = new Injector($module, __DIR__ . '/tmp');
        $resource = $injector->getInstance(ResourceInterface::class);
        $repository = $injector->getInstance(QueryRepositoryInterface::class);
        $mid = 'app://self/transitive/concurrent-mid';
        $top = 'app://self/transitive/concurrent-top';

        ConcurrentMid::$cid = 'old';
        $this->atOnce(static fn () => $resource->get($mid), static fn () => $resource->get($mid));

        ConcurrentMid::$cid = 'new';
        $repository->purge(new Uri($mid));
        $resource->get($mid);
        $resource->get($top);
        $this->assertNotNull($repository->get(new Uri($top)));

        $repository->purge(new Uri('app://self/transitive/c?id=new'));
        $this->assertNull($repository->get(new Uri($top)));
    }

    /** @param callable(): mixed ...$requests */
    private function atOnce(callable ...$requests): void
    {
        $fibers = [];
        foreach ($requests as $request) {
            $fiber = new Fiber($request);
            $fiber->start();
            $fibers[] = $fiber;
        }

        while ($fibers = array_filter($fibers, static fn (Fiber $fiber): bool => $fiber->isSuspended())) {
            foreach ($fibers as $fiber) {
                $fiber->resume();
            }
        }
    }
}
