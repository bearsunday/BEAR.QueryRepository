<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Log;

use Closure;
use Koriym\SemanticLogger\LogJson;
use Override;

use function array_slice;
use function bin2hex;
use function chmod;
use function count;
use function error_log;
use function file_put_contents;
use function glob;
use function gmdate;
use function is_dir;
use function json_encode;
use function microtime;
use function mkdir;
use function random_bytes;
use function rename;
use function rsort;
use function sprintf;
use function unlink;

use const JSON_PRETTY_PRINT;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Writes one timestamped file per session plus `latest.json`
 *
 * A write failure goes to `error_log()`, never thrown: this runs at shutdown. Modes are 0700/0600 because sessions carry request URIs and exception text.
 */
final class LogFileWriter implements LogWriterInterface
{
    public const string LATEST = 'latest.json';
    private const string SESSION_GLOB = '[0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9]-[0-9][0-9][0-9][0-9][0-9][0-9]-*.json';

    /**
     * @param int                     $keep  number of timestamped files to retain (the oldest are removed)
     * @param (Closure(): float)|null $clock Unix timestamp with microseconds; defaults to `microtime(true)`, overridable for tests
     */
    public function __construct(
        private string $dir,
        private int $keep = 100,
        private readonly Closure|null $clock = null,
    ) {
    }

    #[Override]
    public function write(LogJson $log): void
    {
        if ($log->isEmpty()) {
            return;
        }

        $json = json_encode($log, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false || ! $this->prepareDir()) {
            return;
        }

        $now = $this->clock !== null ? ($this->clock)() : microtime(true);
        $seconds = (int) $now;
        $micro = (int) (($now - (float) $seconds) * 1000000.0);
        $name = sprintf('%s-%06d-%s.json', gmdate('Ymd-His', $seconds), $micro, bin2hex(random_bytes(3)));
        if (! $this->put($this->dir . '/' . $name, $json)) {
            return;
        }

        $this->putLatest($json);
        $this->prune();
    }

    private function prepareDir(): bool
    {
        // The last is_dir() covers a sibling process winning the mkdir
        if (is_dir($this->dir) || @mkdir($this->dir, 0700, true) || is_dir($this->dir)) {
            return true;
        }

        error_log('QueryRepository log: cannot create the log directory ' . $this->dir);

        return false;
    }

    private function put(string $path, string $json): bool
    {
        if (@file_put_contents($path, $json) === false) {
            error_log('QueryRepository log: cannot write ' . $path);

            return false;
        }

        @chmod($path, 0600);

        return true;
    }

    /** Renamed into place so a concurrent reader sees either the old session or the new one */
    private function putLatest(string $json): void
    {
        $latest = $this->dir . '/' . self::LATEST;
        $pending = $latest . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if ($this->put($pending, $json) && @rename($pending, $latest)) {
            return;
        }

        @unlink($pending);
    }

    private function prune(): void
    {
        $files = glob($this->dir . '/' . self::SESSION_GLOB);
        if ($files === false || count($files) <= $this->keep) {
            return;
        }

        rsort($files);
        foreach (array_slice($files, $this->keep) as $stale) {
            @unlink($stale);
        }
    }
}
