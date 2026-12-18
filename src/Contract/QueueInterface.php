<?php

declare(strict_types=1);

namespace Irice\QueueLite\Contract;

use Irice\QueueLite\Message\JobEnvelope;
use Irice\QueueLite\Message\PushOptions;

interface QueueInterface
{
    /**
     * @param array<string, mixed> $payload
     */
    public function push(string $jobName, array $payload = [], ?PushOptions $options = null): string;

    public function pushJob(JobInterface $job, ?PushOptions $options = null): string;

    /**
     * Push a job that becomes available after $delaySeconds.
     *
     * @param array<string, mixed> $payload
     */
    public function later(int $delaySeconds, string $jobName, array $payload = [], ?PushOptions $options = null): string;

    /**
     * Heartbeat for long-running handlers: keep the reserved job invisible to other workers for
     * at least $seconds more seconds (default: the driver's visibility timeout).
     *
     * Returns false when the reservation has been lost; the handler should then stop working on
     * the job. Drivers without expiring reservations (sync, custom drivers that do not implement
     * {@see TouchableDriverInterface}) always return true.
     */
    public function touch(JobEnvelope $envelope, ?int $seconds = null): bool;

    public function driver(): DriverInterface;
}
