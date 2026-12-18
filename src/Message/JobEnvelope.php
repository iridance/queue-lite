<?php

declare(strict_types=1);

namespace Irice\QueueLite\Message;

use Irice\QueueLite\Contract\JobInterface;

/**
 * Immutable description of a job as stored/received by a driver.
 */
final readonly class JobEnvelope
{
    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $driverMeta Driver-specific data (DB row id, SQS receipt handle, ...).
     */
    public function __construct(
        public string $id,
        public string $queue,
        public string $jobName,
        public array $payload = [],
        public int $attempts = 0,
        public int $maxAttempts = 3,
        public int $availableAt = 0,
        public int $createdAt = 0,
        public array $driverMeta = [],
    ) {
    }

    /**
     * Rebuild the job object when the job name is a class implementing JobInterface.
     */
    public function toJob(): ?JobInterface
    {
        if (is_a($this->jobName, JobInterface::class, true)) {
            /** @var class-string<JobInterface> $class */
            $class = $this->jobName;

            return $class::fromPayload($this->payload);
        }

        return null;
    }

    public function withAttempts(int $attempts): self
    {
        return new self(
            $this->id,
            $this->queue,
            $this->jobName,
            $this->payload,
            $attempts,
            $this->maxAttempts,
            $this->availableAt,
            $this->createdAt,
            $this->driverMeta,
        );
    }

    /**
     * @param array<string, mixed> $driverMeta
     */
    public function withDriverMeta(array $driverMeta): self
    {
        return new self(
            $this->id,
            $this->queue,
            $this->jobName,
            $this->payload,
            $this->attempts,
            $this->maxAttempts,
            $this->availableAt,
            $this->createdAt,
            $driverMeta,
        );
    }
}
