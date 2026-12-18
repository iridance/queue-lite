<?php

declare(strict_types=1);

namespace Irice\QueueLite;

use Irice\QueueLite\Contract\DriverInterface;
use Irice\QueueLite\Contract\JobInterface;
use Irice\QueueLite\Contract\NamedJobInterface;
use Irice\QueueLite\Contract\QueueInterface;
use Irice\QueueLite\Contract\TouchableDriverInterface;
use Irice\QueueLite\Message\JobEnvelope;
use Irice\QueueLite\Message\PushOptions;

/**
 * Facade over a queue driver.
 */
final class Queue implements QueueInterface
{
    public function __construct(
        private readonly DriverInterface $driver,
    ) {
    }

    public function push(string $jobName, array $payload = [], ?PushOptions $options = null): string
    {
        return $this->driver->push($jobName, $payload, $options);
    }

    public function pushJob(JobInterface $job, ?PushOptions $options = null): string
    {
        $options = PushOptions::from($options);
        if ($options->queue === null && $job->getQueue() !== null) {
            $options = $options->withQueue($job->getQueue());
        }

        $jobName = $job instanceof NamedJobInterface ? $job->getJobName() : $job::class;

        return $this->driver->push($jobName, $job->toPayload(), $options);
    }

    public function later(int $delaySeconds, string $jobName, array $payload = [], ?PushOptions $options = null): string
    {
        return $this->driver->push($jobName, $payload, PushOptions::from($options)->withDelaySeconds($delaySeconds));
    }

    public function touch(JobEnvelope $envelope, ?int $seconds = null): bool
    {
        if ($this->driver instanceof TouchableDriverInterface) {
            return $this->driver->touch($envelope, $seconds);
        }

        return true;
    }

    public function driver(): DriverInterface
    {
        return $this->driver;
    }
}
