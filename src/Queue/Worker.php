<?php

namespace Bref\LaravelBridge\Queue;

use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Queue\Worker as LaravelWorker;

class Worker extends LaravelWorker
{
    public function runSqsJob(Job $job, string $connectionName, WorkerOptions $options): void
    {
        // @phpstan-ignore-next-line
        if (isset($this->resetScope)) {
            ($this->resetScope)();
        }

        pcntl_async_signals(true);

        pcntl_signal(SIGALRM, function () use ($job, $options) {
            // The job timed out: like Laravel's worker, fail it if it used its last attempt (or if it
            // fails on timeout), with Laravel's timeout exception
            $e = TimeoutExceededException::forJob($job);
            $this->markJobAsFailedIfWillExceedMaxAttempts($job->getConnectionName(), $job, (int) $options->maxTries, $e);
            $this->markJobAsFailedIfWillExceedMaxExceptions($job->getConnectionName(), $job, $e);
            $this->markJobAsFailedIfItShouldFailOnTimeout($job->getConnectionName(), $job, $e);

            // Otherwise retry it after its backoff. Laravel's worker lets the queue deliver it again,
            // but SQS would only do it after the visibility timeout, and would count it as a crash
            // (the message goes to the dead letter queue after a few receives)
            if (! $job->hasFailed() && ! $job->isDeleted()) {
                $job->release($this->calculateBackoff($job, $options));
            }

            // exit so that PHP will shutdown and close DB connections etc.
            exit(1);
        });

        pcntl_alarm(
            max($this->timeoutForJob($job, $options), 0)
        );

        $this->runJob($job, $connectionName, $options);

        pcntl_alarm(0); // cancel the previous alarm
    }
}
