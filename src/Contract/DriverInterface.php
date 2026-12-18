<?php

declare(strict_types=1);

namespace Irice\QueueLite\Contract;

use Throwable;
use Irice\QueueLite\Message\JobEnvelope;
use Irice\QueueLite\Message\PushOptions;

interface DriverInterface
{
    /**
     * Enqueue a job and return its ID.
     *
     * @param array<string, mixed> $payload
     */
    public function push(string $jobName, array $payload, ?PushOptions $options = null): string;

    /**
     * Reserve the next available job, or null when the queue is empty.
     * The returned envelope has its attempts counter incremented.
     *
     * @param int $waitSeconds Long-poll wait time (driver dependent; 0 = no wait).
     */
    public function reserve(string $queue = 'default', int $waitSeconds = 0): ?JobEnvelope;

    /**
     * Mark a reserved job as done (delete it).
     */
    public function ack(JobEnvelope $envelope): void;

    /**
     * Return a reserved job to the queue, available again after $delaySeconds.
     */
    public function release(JobEnvelope $envelope, int $delaySeconds = 0): void;

    /**
     * Mark a reserved job as permanently failed.
     */
    public function fail(JobEnvelope $envelope, Throwable $exception): void;
}
