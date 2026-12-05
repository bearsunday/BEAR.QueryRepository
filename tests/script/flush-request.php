<?php

/**
 * One request that ends without flushing, the way a real one does
 *
 * Nothing here calls flush(): the session has to reach the writers through the end of the
 * process, so a test can prove the log was written anyway.
 *
 * Usage: php flush-request.php <logDir> [--exit] [--throw] [--receiver] [--compiled]
 *   --exit      stop with exit(0) after the GET, as a 304 bootstrap does
 *   --throw     bind a destination that throws, to prove it does not change the exit code
 *   --receiver  add a writer with MultiBinder, which appends to <logDir>/receiver.jsonl
 *   --compiled  build the log module alone with Ray.Compiler into <logDir>/di and record a scope by hand
 */

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\QueryRepository\Log\Context\CacheHitContext;
use BEAR\QueryRepository\Log\Context\GetContext;
use BEAR\QueryRepository\Log\LogStreamWriter;
use BEAR\QueryRepository\Log\LogWriterInterface;
use BEAR\RepositoryModule\Annotation\CacheLog;
use BEAR\Resource\ResourceInterface;
use Koriym\SemanticLogger\LogJson;
use Koriym\SemanticLogger\SemanticLoggerInterface;
use Override;
use Ray\Compiler\CompiledInjector;
use Ray\Compiler\Compiler;
use Ray\Di\AbstractModule;
use Ray\Di\Injector;
use Ray\Di\MultiBinder;
use RuntimeException;

use function dirname;
use function in_array;
use function mkdir;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$logDir = (string) ($argv[1] ?? '');
$compiled = in_array('--compiled', $argv, true);
$module = new DevQueryRepositoryLogModule($logDir, module: $compiled ? null : ModuleFactory::getInstance('FakeVendor\HelloWorld'));
if (in_array('--throw', $argv, true)) {
    $module->override(new class extends AbstractModule {
        protected function configure(): void
        {
            $this->bind(LogWriterInterface::class)->toInstance(new class implements LogWriterInterface {
                #[Override]
                public function write(LogJson $log): void
                {
                    throw new RuntimeException('the log volume is not mounted');
                }
            });
        }
    });
}

if (in_array('--receiver', $argv, true)) {
    $module->install(new class ($logDir . '/receiver.jsonl') extends AbstractModule {
        public function __construct(private readonly string $stream)
        {
            parent::__construct();
        }

        protected function configure(): void
        {
            MultiBinder::newInstance($this, LogWriterInterface::class)->addBinding()->toInstance(new LogStreamWriter($this->stream));
        }
    });
}

if ($compiled) {
    $scriptDir = $logDir . '/di';
    mkdir($scriptDir, 0700, true);
    (new Compiler())->compile($module, $scriptDir);
    $logger = (new CompiledInjector($scriptDir))->getInstance(SemanticLoggerInterface::class, CacheLog::class);
    $logger->close(new CacheHitContext('view'), $logger->open(new GetContext('page://self/html/blog-posting')));

    return;
}

$injector = new Injector($module, dirname(__DIR__) . '/tmp');
$injector->getInstance(ResourceInterface::class)->get('page://self/html/blog-posting');

if (in_array('--exit', $argv, true)) {
    exit(0); // the 304 path: the bootstrap stops here
}
