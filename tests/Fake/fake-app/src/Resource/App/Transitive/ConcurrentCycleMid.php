<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App\Transitive;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\ResourceInterface;
use BEAR\Resource\ResourceObject;
use Swoole\Coroutine;
use Swoole\Coroutine\WaitGroup;

/** Names c from its body, so a resource that depends on it runs it; reads concurrent-cycle-child in a coroutine it starts */
#[Cacheable]
class ConcurrentCycleMid extends ResourceObject
{
    /** Runs beyond this start no coroutine, so a cycle that does not end fails the test without exhausting memory */
    private const int ENDLESS = 3;

    public static int $runs = 0;

    public function __construct(
        private readonly ResourceInterface $resource,
    ) {
    }

    #[DependsOn(uri: 'app://self/transitive/c?id={cid}')]
    public function onGet(): static
    {
        $this->body = ['cid' => 'cycle'];
        if (++self::$runs > self::ENDLESS) {
            return $this;
        }

        $wg = new WaitGroup();
        $wg->add();
        Coroutine::create(function () use ($wg): void {
            try {
                $this->resource->get('app://self/transitive/concurrent-cycle-child');
            } finally {
                $wg->done();
            }
        });
        $wg->wait();

        return $this;
    }
}
