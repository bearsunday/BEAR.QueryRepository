<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\QueryRepository\Log\Context\GetContext;
use BEAR\QueryRepository\Log\LogFileWriter;
use BEAR\QueryRepository\Log\LogFlush;
use BEAR\RepositoryModule\Annotation\CacheLog;
use FilesystemIterator;
use Koriym\SemanticLogger\NullSemanticLogger;
use Koriym\SemanticLogger\SemanticLogger;
use Koriym\SemanticLogger\SemanticLoggerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ray\Di\Injector;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

use function array_map;
use function array_merge;
use function assert;
use function bin2hex;
use function escapeshellarg;
use function exec;
use function file_exists;
use function file_get_contents;
use function glob;
use function implode;
use function ini_set;
use function is_dir;
use function json_decode;
use function putenv;
use function random_bytes;
use function restore_error_handler;
use function rmdir;
use function set_error_handler;
use function sys_get_temp_dir;
use function unlink;

use const PHP_BINARY;

/**
 * The flush boundary: a request that never calls flush() must still leave its log
 *
 * Recording is worth nothing if the session dies with the request, and a transfer-time hook
 * cannot cover the ways a request really ends. These tests drive the two that matter through a
 * real process: a request that returns, and a request that exits.
 */
class LogFlushTest extends TestCase
{
    private string $logDir = '';
    private string $errorLog = '';
    private Injector|null $injector = null;

    protected function setUp(): void
    {
        // A random suffix, not the pid: a predictable path in a world-writable directory lets a
        // local user pre-create it and read or redirect what the writer puts there
        $this->logDir = sys_get_temp_dir() . '/qr-flush-test-' . bin2hex(random_bytes(6));
        $this->errorLog = $this->logDir . '.err';
    }

    protected function tearDown(): void
    {
        if (file_exists($this->errorLog)) {
            unlink($this->errorLog);
        }

        if (! is_dir($this->logDir)) {
            return;
        }

        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->logDir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            assert($entry instanceof SplFileInfo);
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }

        rmdir($this->logDir);
    }

    public function testARequestThatNeverFlushesStillWritesItsLog(): void
    {
        $this->runRequest();

        $latest = $this->logDir . '/' . LogFileWriter::LATEST;
        $log = json_decode((string) file_get_contents($latest), true);
        $this->assertIsArray($log);
        $this->assertArrayHasKey('log', $log);
        $this->assertNotSame([], $log['log'], 'the GET scope reached the writer without an explicit flush');
    }

    public function testAnEarlyExitStillWritesItsLog(): void
    {
        // The 304 answer: the bootstrap stops before any transfer of the resource
        $this->runRequest('--exit');

        $this->assertFileExists($this->logDir . '/' . LogFileWriter::LATEST);
    }

    public function testTheSessionIsWrittenWholeAndOnlyOnce(): void
    {
        $this->runRequest();

        $sessions = glob($this->logDir . '/20*.json');
        $this->assertIsArray($sessions);
        $this->assertCount(1, $sessions, 'one request leaves one timestamped session');
    }

    public function testAnEmptySessionIsNotWritten(): void
    {
        // Nothing was recorded: a file would claim the request had no cache activity to show
        (new LogFlush(new LogFileWriter($this->logDir)))->flush(new SemanticLogger());

        $this->assertFalse(is_dir($this->logDir));
    }

    public function testAFlushLeavesTheLoggerAtTheTopLevel(): void
    {
        $logger = new SemanticLogger();
        $logger->open(new GetContext('page://self/unclosed'));

        (new LogFlush(new LogFileWriter($this->logDir)))->flush($logger);

        $this->assertStringContainsString('unclosed_at_flush', (string) file_get_contents($this->logDir . '/' . LogFileWriter::LATEST));
        $this->assertTrue($logger->isTopLevel(), 'the scope left open does not reach the next session');
    }

    public function testAWriterThatThrowsDoesNotChangeHowTheRequestEnded(): void
    {
        // Thrown from a shutdown callback it would be an uncaught fatal with exit code 255,
        // after the response had already been written
        $this->runRequest('--throw');

        $this->assertFileDoesNotExist($this->logDir . '/' . LogFileWriter::LATEST, 'the destination failed, as the fixture intends');
    }

    /** @return array<string, array{list<string>}> */
    public static function injectors(): array
    {
        return [
            'Injector' => [['--receiver']],
            'CompiledInjector' => [['--receiver', '--compiled']],
        ];
    }

    /** @param list<string> $args */
    #[DataProvider('injectors')]
    public function testAWriterAddedWithMultiBinderGetsTheSessionBesideTheBoundOne(array $args): void
    {
        $this->runRequest(...$args);

        $this->assertFileExists($this->logDir . '/' . LogFileWriter::LATEST, 'adding a receiver replaces no binding of the log module');
        $this->assertStringContainsString('"type":"get"', (string) file_get_contents($this->logDir . '/receiver.jsonl'));
    }

    public function testTheModuleBindsOneRecordingLoggerPerProcess(): void
    {
        $logger = $this->injector()->getInstance(SemanticLoggerInterface::class, CacheLog::class);

        $this->assertInstanceOf(SemanticLogger::class, $logger);
        $this->assertSame($logger, $this->injector()->getInstance(SemanticLoggerInterface::class, CacheLog::class));
    }

    public function testARoadRunnerWorkerRecordsNothingAndSaysSo(): void
    {
        // The provider runs while the injector builds the logger. A host with a warning-to-exception
        // handler would turn a trigger_error() there into a boot failure, so error_log() reports it.
        $previous = ini_set('error_log', $this->errorLog);
        set_error_handler(static function (int $no, string $message): bool {
            throw new RuntimeException($message);
        });
        putenv('RR_MODE=http');
        try {
            $logger = $this->injector()->getInstance(SemanticLoggerInterface::class, CacheLog::class);
        } finally {
            putenv('RR_MODE');
            restore_error_handler();
            ini_set('error_log', $previous === false ? '' : $previous);
        }

        $this->assertInstanceOf(NullSemanticLogger::class, $logger);
        $this->assertStringContainsString('recording is off', (string) file_get_contents($this->errorLog));
    }

    private function injector(): Injector
    {
        return $this->injector ??= new Injector(
            new DevQueryRepositoryLogModule($this->logDir, module: ModuleFactory::getInstance('FakeVendor\HelloWorld')),
            __DIR__ . '/tmp',
        );
    }

    private function runRequest(string ...$args): void
    {
        $arguments = array_map('escapeshellarg', array_merge([$this->logDir], $args));
        $command = escapeshellarg(PHP_BINARY)
            . ' ' . escapeshellarg(__DIR__ . '/script/flush-request.php')
            . ' ' . implode(' ', $arguments) . ' 2>&1';
        exec($command, $output, $code);
        $this->assertSame(0, $code, implode("\n", $output));
    }
}
