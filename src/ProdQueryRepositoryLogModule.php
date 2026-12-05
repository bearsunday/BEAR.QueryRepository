<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\QueryRepository\Log\CacheLoggerProvider;
use BEAR\QueryRepository\Log\KeepMutationsAndFailures;
use BEAR\QueryRepository\Log\LogFlush;
use BEAR\QueryRepository\Log\LogFlushProvider;
use BEAR\QueryRepository\Log\LogStreamWriter;
use BEAR\QueryRepository\Log\LogWriterInterface;
use BEAR\QueryRepository\Log\PolicyLogWriter;
use BEAR\QueryRepository\Log\RetentionPolicyInterface;
use BEAR\RepositoryModule\Annotation\CacheLog;
use BEAR\RepositoryModule\Annotation\LogDestination;
use Koriym\SemanticLogger\SemanticLoggerInterface;
use Override;
use Ray\Di\AbstractModule;
use Ray\Di\MultiBinder;
use Ray\Di\Scope;

/**
 * Records every session, writes the ones that can explain an incident
 *
 * A healthy read is measurably empty of information, so the session is buffered and judged at
 * flush: mutations, effects that were intended and did not happen, and a sample survive as one
 * JSON line each. The line is who else knows: a pool that is down is an availability event its own
 * monitoring sees first, while a write the pool silently refused has no other witness. What this buys is
 * forensics, not monitoring - hit rates and capacity belong to metrics, which are cheaper and
 * more accurate at it. What metrics cannot answer is which tags a purge reached, because a
 * cache write that never happened leaves nothing behind but this log.
 *
 * Requires a host where one process serves one request (PHP-FPM, a CLI script): the session is
 * written when the process shuts down. On a RoadRunner worker or inside a Swoole coroutine
 * recording stays off and `error_log()` says so, because nothing would drain the session; see
 * issue #179. A long-lived CLI consumer is the same hazard and is not detectable.
 *
 * An app that wants to force full recording implements RetentionPolicyInterface and binds it
 * after installing this module - the writer resolves the policy through DI, so the app's binding
 * wins.
 */
final class ProdQueryRepositoryLogModule extends AbstractModule
{
    private const string STREAM = self::class . '.stream';
    private const string SAMPLE_RATE = self::class . '.sampleRate';

    /**
     * @param string $stream     `php://stdout` for a collector, or a file path
     * @param int    $sampleRate keep 1 healthy session in N as a baseline; 0 disables sampling
     */
    public function __construct(
        private string $stream = 'php://stdout',
        private int $sampleRate = 0,
        AbstractModule|null $module = null,
    ) {
        parent::__construct($module);
    }

    #[Override]
    protected function configure(): void
    {
        $this->bind()->annotatedWith(self::SAMPLE_RATE)->toInstance($this->sampleRate);
        $this->bind()->annotatedWith(self::STREAM)->toInstance($this->stream);
        $this->bind(RetentionPolicyInterface::class)->toConstructor(KeepMutationsAndFailures::class, ['sampleRate' => self::SAMPLE_RATE]);
        $this->bind(LogWriterInterface::class)->annotatedWith(LogDestination::class)->toConstructor(LogStreamWriter::class, ['stream' => self::STREAM]);
        $this->bind(LogWriterInterface::class)->toConstructor(PolicyLogWriter::class, ['writer' => LogDestination::class]);
        // LogFlushProvider injects this set, which must exist even when an app adds no writer
        MultiBinder::newInstance($this, LogWriterInterface::class);
        $this->bind(LogFlush::class)->toProvider(LogFlushProvider::class);
        $this->bind(SemanticLoggerInterface::class)->annotatedWith(CacheLog::class)->toProvider(CacheLoggerProvider::class)->in(Scope::SINGLETON);
    }
}
