<?php

namespace Tests\Runtime\Support;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use RuntimeException;
use Tests\Concurrency\Support\FileBarrier;

/**
 * Test-only queued job for verifying real database queue retries, recovery,
 * and terminal failed_jobs persistence without modifying production jobs.
 */
class FailingRuntimeTestJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    /**
     * @var array<int, int>
     */
    public array $backoff = [0, 0];

    public function __construct(
        public string $counterDir,
        public string $mode // 'recover_on_second' | 'always_fail'
    ) {
    }

    public function handle(): void
    {
        $barrier = new FileBarrier($this->counterDir);
        $attemptNumber = $barrier->incrementCounter("attempts_{$this->mode}");

        if ($this->mode === 'always_fail') {
            throw new RuntimeException("Controlled terminal queue failure (attempt {$attemptNumber}).");
        }

        if ($this->mode === 'recover_on_second' && $attemptNumber === 1) {
            throw new RuntimeException('Controlled transient queue failure on attempt 1.');
        }

        $barrier->incrementCounter("succeeded_{$this->mode}");
    }
}
