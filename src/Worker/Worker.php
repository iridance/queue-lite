<?php

declare(strict_types=1);

namespace Irice\QueueLite\Worker;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;
use Irice\QueueLite\Contract\ClockInterface;
use Irice\QueueLite\Contract\DriverInterface;
use Irice\QueueLite\Contract\HandlerResolverInterface;
use Irice\QueueLite\Contract\RetryStrategyInterface;
use Irice\QueueLite\Exception\HandlerNotFoundException;
use Irice\QueueLite\Retry\ExponentialBackoffStrategy;
use Irice\QueueLite\Support\SystemClock;

/**
 * Pulls jobs from a driver and executes their handlers.
 *
 * Success -> ack. Failure with attempts < maxAttempts -> release with retry delay.
 * Failure with attempts >= maxAttempts -> fail.
 * No handler for the job name -> fail immediately (retrying cannot help).
 */
final class Worker
{
    private bool $shouldStop = false;
    private int $processed = 0;
    private readonly LoggerInterface $logger;
    private readonly ClockInterface $clock;
    private readonly RetryStrategyInterface $retryStrategy;

    public function __construct(
        private readonly DriverInterface $driver,
        private readonly HandlerResolverInterface $resolver,
        ?RetryStrategyInterface $retryStrategy = null,
        ?LoggerInterface $logger = null,
        ?ClockInterface $clock = null,
    ) {
        $this->retryStrategy = $retryStrategy ?? new ExponentialBackoffStrategy();
        $this->logger = $logger ?? new NullLogger();
        $this->clock = $clock ?? new SystemClock();
    }

    /**
     * Reserve and process at most one job. Returns true if a job was reserved.
     */
    public function processNext(string $queue, WorkerOptions $options = new WorkerOptions()): bool
    {
        $envelope = $this->driver->reserve($queue, $options->waitSeconds);
        if ($envelope === null) {
            return false;
        }

        $context = [
            'job_id' => $envelope->id,
            'queue' => $envelope->queue,
            'job_name' => $envelope->jobName,
            'attempts' => $envelope->attempts,
            'max_attempts' => $envelope->maxAttempts,
        ];

        $this->logger->info('queue.job.start', $context);

        try {
            $handler = $this->resolver->resolve($envelope->jobName);
            $handler->handle($envelope);
        } catch (HandlerNotFoundException $e) {
            $this->driver->fail($envelope, $e);
            $this->logger->error('queue.job.failed', $context + ['reason' => 'handler_not_found', 'exception' => $e]);
            $this->processed++;

            return true;
        } catch (Throwable $e) {
            if ($envelope->attempts < $envelope->maxAttempts) {
                $delay = $this->retryStrategy->delayFor($envelope->attempts);
                $this->driver->release($envelope, $delay);
                $this->logger->warning('queue.job.retry', $context + [
                    'retry_in' => $delay,
                    'exception' => $e,
                ]);
            } else {
                $this->driver->fail($envelope, $e);
                $this->logger->error('queue.job.failed', $context + ['exception' => $e]);
            }

            $this->processed++;

            return true;
        }

        $this->driver->ack($envelope);
        $this->logger->info('queue.job.ack', $context);
        $this->processed++;

        return true;
    }

    /**
     * Run the worker loop until a stop condition is met.
     *
     * @return int Number of jobs processed in this run.
     */
    public function run(string $queue, WorkerOptions $options = new WorkerOptions()): int
    {
        $this->shouldStop = false;
        $this->processed = 0;
        $this->registerSignalHandlers();

        $startedAt = $this->clock->now();
        $this->logger->info('queue.worker.start', ['queue' => $queue]);

        while (!$this->shouldStop) {
            if ($options->maxJobs !== null && $this->processed >= $options->maxJobs) {
                $this->logger->info('queue.worker.stop', ['reason' => 'max_jobs']);
                break;
            }
            if ($options->maxTimeSeconds !== null && $this->clock->now() - $startedAt >= $options->maxTimeSeconds) {
                $this->logger->info('queue.worker.stop', ['reason' => 'max_time']);
                break;
            }
            if ($options->memoryLimitMb !== null && memory_get_usage(true) > $options->memoryLimitMb * 1024 * 1024) {
                $this->logger->info('queue.worker.stop', ['reason' => 'memory', 'usage' => memory_get_usage(true)]);
                break;
            }

            try {
                $didWork = $this->processNext($queue, $options);
            } catch (Throwable $e) {
                // Driver/infrastructure error (e.g. DB connection lost): log and back off.
                $this->logger->error('queue.worker.error', ['queue' => $queue, 'exception' => $e]);
                $didWork = false;
            }

            if (!$didWork) {
                if ($options->stopWhenEmpty) {
                    $this->logger->info('queue.worker.stop', ['reason' => 'empty']);
                    break;
                }
                if ($options->waitSeconds <= 0) {
                    $this->clock->sleep((float) max(0, $options->sleepSeconds));
                }
            }

            $this->dispatchSignals();
        }

        $this->logger->info('queue.worker.exit', ['queue' => $queue, 'processed' => $this->processed]);

        return $this->processed;
    }

    /**
     * Ask the loop to stop after the current job.
     */
    public function stop(): void
    {
        $this->shouldStop = true;
    }

    public function processedCount(): int
    {
        return $this->processed;
    }

    private function registerSignalHandlers(): void
    {
        if (!function_exists('pcntl_signal') || !function_exists('pcntl_async_signals')) {
            return;
        }

        pcntl_async_signals(true);
        $handler = function (int $signal): void {
            $this->logger->info('queue.worker.signal', ['signal' => $signal]);
            $this->shouldStop = true;
        };
        pcntl_signal(SIGTERM, $handler);
        pcntl_signal(SIGINT, $handler);
        if (defined('SIGQUIT')) {
            pcntl_signal(SIGQUIT, $handler);
        }
    }

    private function dispatchSignals(): void
    {
        if (function_exists('pcntl_signal_dispatch')) {
            pcntl_signal_dispatch();
        }
    }
}
