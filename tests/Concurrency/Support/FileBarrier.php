<?php

namespace Tests\Concurrency\Support;

use RuntimeException;

/**
 * File-based deterministic ready/release barrier and atomic cross-process counter
 * for multi-process MariaDB concurrency verification on Windows and Linux.
 */
final class FileBarrier
{
    public function __construct(
        private readonly string $directory
    ) {
        if (! is_dir($this->directory) && ! mkdir($this->directory, 0777, true) && ! is_dir($this->directory)) {
            throw new RuntimeException("Failed to create barrier directory [{$this->directory}].");
        }
    }

    public function directory(): string
    {
        return $this->directory;
    }

    public function markReady(int $workerIndex): void
    {
        $path = $this->directory . DIRECTORY_SEPARATOR . "ready.{$workerIndex}";
        file_put_contents($path, (string) getmypid(), LOCK_EX);
    }

    public function waitForRelease(float $timeoutSeconds = 10.0): void
    {
        $releasePath = $this->directory . DIRECTORY_SEPARATOR . 'release.go';
        $deadline = microtime(true) + $timeoutSeconds;

        while (! is_file($releasePath)) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('Worker timed out waiting for barrier release.');
            }
            usleep(2000);
        }
    }

    public function waitForAllReadyAndRelease(int $expectedWorkers, float $timeoutSeconds = 10.0): float
    {
        $deadline = microtime(true) + $timeoutSeconds;

        while (true) {
            $readyCount = 0;
            for ($i = 0; $i < $expectedWorkers; $i++) {
                if (is_file($this->directory . DIRECTORY_SEPARATOR . "ready.{$i}")) {
                    $readyCount++;
                }
            }

            if ($readyCount >= $expectedWorkers) {
                break;
            }

            if (microtime(true) > $deadline) {
                throw new RuntimeException(
                    "Parent barrier timed out waiting for workers ({$readyCount}/{$expectedWorkers} ready)."
                );
            }

            usleep(2000);
        }

        $releaseTs = microtime(true);
        file_put_contents(
            $this->directory . DIRECTORY_SEPARATOR . 'release.go',
            (string) $releaseTs,
            LOCK_EX
        );

        return $releaseTs;
    }

    public function incrementCounter(string $name): int
    {
        $path = $this->directory . DIRECTORY_SEPARATOR . "counter.{$name}.txt";
        $fp = fopen($path, 'c+');
        if ($fp === false) {
            throw new RuntimeException("Unable to open counter file [{$path}].");
        }

        try {
            if (! flock($fp, LOCK_EX)) {
                throw new RuntimeException("Unable to lock counter file [{$path}].");
            }

            rewind($fp);
            $raw = stream_get_contents($fp);
            $next = (is_string($raw) && trim($raw) !== '' ? (int) trim($raw) : 0) + 1;

            rewind($fp);
            ftruncate($fp, 0);
            fwrite($fp, (string) $next);
            fflush($fp);
            flock($fp, LOCK_UN);

            return $next;
        } finally {
            fclose($fp);
        }
    }

    public function readCounter(string $name): int
    {
        $path = $this->directory . DIRECTORY_SEPARATOR . "counter.{$name}.txt";
        if (! is_file($path)) {
            return 0;
        }

        $raw = file_get_contents($path);

        return is_string($raw) && trim($raw) !== '' ? (int) trim($raw) : 0;
    }

    public function cleanup(): void
    {
        if (! is_dir($this->directory)) {
            return;
        }

        $items = scandir($this->directory);
        if (is_array($items)) {
            foreach ($items as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                $full = $this->directory . DIRECTORY_SEPARATOR . $item;
                if (is_file($full)) {
                    @unlink($full);
                }
            }
        }

        @rmdir($this->directory);
    }
}
