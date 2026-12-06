<?php

declare(strict_types=1);

/**
 * Generate class, package (PlantUML), and DI object graph (Graphviz) diagrams under build/
 */

$root = dirname(__DIR__);
$outDir = $root . '/build';
if (! is_dir($outDir)) {
    mkdir($outDir, 0777, true);
}

$pcd = $root . '/vendor/bin/php-class-diagram';
$src = $root . '/src';
$hasPlantUml = trim((string) shell_exec('command -v plantuml 2>/dev/null')) !== '';

$excludeNoise = "--exclude='Log/Context' --exclude='*Module.php' --exclude='Exception'";
$pumlTargets = [
    'class-diagram' => "--disable-class-properties --disable-class-methods --disable-class-name-summary {$excludeNoise}",
    'package-diagram' => '--package-diagram',
    'class-diagram-detail' => "--hide-private {$excludeNoise}",
];

$generated = [];
foreach ($pumlTargets as $name => $options) {
    $pumlFile = $outDir . '/' . $name . '.puml';
    passthru(sprintf('%s %s %s > %s', escapeshellarg($pcd), $options, escapeshellarg($src), escapeshellarg($pumlFile)), $exitCode);
    if ($exitCode !== 0) {
        exit($exitCode);
    }

    $generated[] = 'build/' . $name . '.puml';
    if ($hasPlantUml) {
        $svgFile = $outDir . '/' . $name . '.svg';
        passthru(sprintf('plantuml -pipe -tsvg < %s > %s', escapeshellarg($pumlFile), escapeshellarg($svgFile)), $exitCode);
        if ($exitCode !== 0) {
            exit($exitCode);
        }

        $generated[] = 'build/' . $name . '.svg';
    }
}

passthru(sprintf('%s %s %s', escapeshellarg(PHP_BINARY), escapeshellarg($root . '/bin/gen_og.php'), escapeshellarg($outDir)), $exitCode);
if ($exitCode !== 0) {
    exit($exitCode);
}

$hasDot = trim((string) shell_exec('command -v dot 2>/dev/null')) !== '';
foreach (['qr', 'cacheable', 'donut'] as $name) {
    $generated[] = 'build/' . $name . '.dot';
    if ($hasDot) {
        $generated[] = 'build/' . $name . '.svg';
    }
}

echo "Generated diagrams:\n";
foreach ($generated as $file) {
    echo "  - {$file}\n";
}

if (! $hasPlantUml) {
    echo "\nTip: install plantuml (e.g. brew install plantuml) to also render build/*.puml to SVG, or open .puml files in PhpStorm.\n";
}

if (! $hasDot) {
    echo "\nTip: install graphviz (dot) to also render build/*.dot to SVG.\n";
}
