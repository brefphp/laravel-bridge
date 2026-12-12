<?php

declare(strict_types=1);

namespace Bref\LaravelBridge\Tests\Queue;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use RuntimeException;
use Throwable;

/**
 * A job without `$tries` nor `$backoff`: the settings of the queue apply.
 */
class RetriedJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $failureFile, public bool $timesOut = false)
    {
        if ($timesOut) {
            $this->timeout = 1;
        }
    }

    public $timeout;

    public function handle(): void
    {
        if ($this->timesOut) {
            sleep(5);
        }

        throw new RuntimeException('Job failed on purpose');
    }

    public function failed(Throwable $exception): void
    {
        file_put_contents($this->failureFile, get_class($exception));
    }
}
