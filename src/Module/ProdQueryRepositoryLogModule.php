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
 * Requires one process per request (PHP-FPM, a CLI script): the session is written at shutdown. On a
 * RoadRunner worker or Swoole coroutine recording stays off and `error_log()` says so (issue #179).
 * Bind a RetentionPolicyInterface after installing this module to override what is kept.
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
        MultiBinder::newInstance($this, LogWriterInterface::class);
        $this->bind(LogFlush::class)->toProvider(LogFlushProvider::class);
        $this->bind(SemanticLoggerInterface::class)->annotatedWith(CacheLog::class)->toProvider(CacheLoggerProvider::class)->in(Scope::SINGLETON);
    }
}
