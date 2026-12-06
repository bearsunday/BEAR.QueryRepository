<?php

declare(strict_types=1);

/**
 * Generate Ray.Di object graph diagrams (.dot and .svg when Graphviz dot is installed)
 *
 * @see https://github.com/ray-di/Ray.ObjectGrapher
 */

use BEAR\QueryRepository\CacheableModule;
use BEAR\QueryRepository\DonutCacheModule;
use BEAR\QueryRepository\QueryRepositoryModule;
use Ray\ObjectGrapher\ObjectGrapher;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
$diagramAutoload = $root . '/vendor-bin/diagram/vendor/autoload.php';
if (is_file($diagramAutoload)) {
    require_once $diagramAutoload;
}

$outDir = $argv[1] ?? $root . '/build';
if (! is_dir($outDir)) {
    mkdir($outDir, 0777, true);
}

$og = new ObjectGrapher();
$hasDot = trim((string) shell_exec('command -v dot 2>/dev/null')) !== '';

$modules = [
    'qr' => new QueryRepositoryModule(),
    'cacheable' => new CacheableModule(),
    'donut' => new DonutCacheModule(),
];

foreach ($modules as $name => $module) {
    $dotFile = $outDir . '/' . $name . '.dot';
    file_put_contents($dotFile, $og($module));
    if ($hasDot) {
        $svgFile = $outDir . '/' . $name . '.svg';
        passthru(sprintf('dot -Tsvg %s -o %s', escapeshellarg($dotFile), escapeshellarg($svgFile)), $exitCode);
        if ($exitCode !== 0) {
            fwrite(STDERR, "dot failed for {$dotFile}\n");
            exit($exitCode);
        }
    }
}
