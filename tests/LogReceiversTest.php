<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\QueryRepository\Log\Context\CacheHitContext;
use BEAR\QueryRepository\Log\Context\GetContext;
use BEAR\QueryRepository\Log\LogFlush;
use BEAR\QueryRepository\Log\TopLevelLogger;
use BEAR\RepositoryModule\Annotation\CacheLog;
use FilesystemIterator;
use Koriym\SemanticLogger\SemanticLoggerInterface;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ray\Compiler\CompiledInjector;
use Ray\Compiler\Compiler;
use Ray\Di\AbstractModule;
use Ray\Di\Injector;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

use function array_column;
use function assert;
use function bin2hex;
use function file_exists;
use function file_get_contents;
use function ini_set;
use function is_dir;
use function mkdir;
use function random_bytes;
use function rmdir;
use function sys_get_temp_dir;
use function unlink;

/** One flush, every receiver: the bound writer gets the session first, then each writer an app adds */
final class LogReceiversTest extends TestCase
{
    private string $logDir = '';
    private string $errorLog = '';

    #[Override]
    protected function setUp(): void
    {
        FakeSessionRecord::$received = [];
        $this->logDir = sys_get_temp_dir() . '/qr-receivers-test-' . bin2hex(random_bytes(6));
        $this->errorLog = $this->logDir . '.err';
    }

    #[Override]
    protected function tearDown(): void
    {
        if (file_exists($this->errorLog)) {
            unlink($this->errorLog);
        }

        $scriptDir = $this->logDir . '-di';
        if (! is_dir($scriptDir)) {
            return;
        }

        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($scriptDir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            assert($entry instanceof SplFileInfo);
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }

        rmdir($scriptDir);
    }

    public function testEveryWriterGetsTheSameSessionTheBoundOneFirst(): void
    {
        (new LogFlush(new FakePrimaryWriter(), [new FakeFirstReceiver(), new FakeSecondReceiver()]))->flush($this->session());

        $this->assertSame(
            [FakePrimaryWriter::class, FakeFirstReceiver::class, FakeSecondReceiver::class],
            array_column(FakeSessionRecord::$received, 0),
        );
        $sessions = array_column(FakeSessionRecord::$received, 1);
        $this->assertSame($sessions[0], $sessions[1], 'one flush: a receiver gets the session the bound writer got');
        $this->assertSame($sessions[0], $sessions[2]);
    }

    public function testAWriterThatThrowsIsReportedAndTheNextStillGetsTheSession(): void
    {
        $flush = new LogFlush(new FakePrimaryWriter(), [new FakeThrowingReceiver(), new FakeSecondReceiver()]);

        $diagnostic = $this->diagnosticsOf(fn () => $flush->flush($this->session()));

        $this->assertSame([FakePrimaryWriter::class, FakeSecondReceiver::class], array_column(FakeSessionRecord::$received, 0));
        $this->assertStringContainsString(FakeThrowingReceiver::class, $diagnostic);
        $this->assertStringContainsString('the event store is down', $diagnostic);
    }

    public function testALoggerThatCannotFlushIsReportedAndNoWriterIsCalled(): void
    {
        $flush = new LogFlush(new FakePrimaryWriter(), [new FakeFirstReceiver()]);

        $diagnostic = $this->diagnosticsOf(static fn () => $flush->flush(new FakeUnflushableLogger()));

        $this->assertSame([], FakeSessionRecord::$received);
        $this->assertStringContainsString('the session cannot be flushed', $diagnostic);
    }

    /** @return array<string, array{AbstractModule}> */
    public static function logModulesAlone(): array
    {
        return [
            'dev' => [new DevQueryRepositoryLogModule(sys_get_temp_dir() . '/qr-receivers-unused')],
            'prod' => [new ProdQueryRepositoryLogModule(sys_get_temp_dir() . '/qr-receivers-unused.jsonl')],
        ];
    }

    #[DataProvider('logModulesAlone')]
    public function testALogModuleWorksWithoutQueryRepositoryModule(AbstractModule $logModule): void
    {
        $logger = (new Injector($logModule, __DIR__ . '/tmp'))->getInstance(SemanticLoggerInterface::class, CacheLog::class);

        $this->assertInstanceOf(TopLevelLogger::class, $logger);
    }

    #[DataProvider('logModulesAlone')]
    public function testALogModuleCompiles(AbstractModule $logModule): void
    {
        $scriptDir = $this->logDir . '-di';
        mkdir($scriptDir, 0700, true);
        (new Compiler())->compile($logModule, $scriptDir);
        $logger = (new CompiledInjector($scriptDir))->getInstance(SemanticLoggerInterface::class, CacheLog::class);

        $this->assertInstanceOf(TopLevelLogger::class, $logger);
    }

    private function session(): TopLevelLogger
    {
        $logger = new TopLevelLogger();
        $logger->close(new CacheHitContext('view'), $logger->open(new GetContext('page://self/receivers')));

        return $logger;
    }

    private function diagnosticsOf(callable $run): string
    {
        $previous = ini_set('error_log', $this->errorLog);
        try {
            $run();
        } finally {
            ini_set('error_log', $previous === false ? '' : $previous);
        }

        return file_exists($this->errorLog) ? (string) file_get_contents($this->errorLog) : '';
    }
}
