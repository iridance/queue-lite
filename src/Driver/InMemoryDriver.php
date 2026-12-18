<?php

declare(strict_types=1);

namespace Irice\QueueLite\Driver;

use Throwable;
use Irice\QueueLite\Contract\ClockInterface;
use Irice\QueueLite\Contract\DriverInterface;
use Irice\QueueLite\Contract\TouchableDriverInterface;
use Irice\QueueLite\Message\JobEnvelope;
use Irice\QueueLite\Message\PushOptions;
use Irice\QueueLite\Support\IdGenerator;
use Irice\QueueLite\Support\SystemClock;

/**
 * In-memory driver for tests in consumer applications.
 *
 * Helpers: pushed() (every envelope ever pushed), acked(), failed(), released().
 */
final class InMemoryDriver implements DriverInterface, TouchableDriverInterface
{
    /** @var array<string, array{envelope: JobEnvelope, reservedAt: ?int}> */
    private array $jobs = [];

    /** @var list<JobEnvelope> */
    private array $pushed = [];

    /** @var list<JobEnvelope> */
    private array $acked = [];

    /** @var list<array{envelope: JobEnvelope, exception: Throwable}> */
    private array $failed = [];

    /** @var list<array{envelope: JobEnvelope, delay: int}> */
    private array $released = [];

    private readonly ClockInterface $clock;

    public function __construct(
        private readonly int $defaultMaxAttempts = 3,
        private readonly string $defaultQueue = 'default',
        private readonly int $visibilityTimeout = 300,
        ?ClockInterface $clock = null,
    ) {
        $this->clock = $clock ?? new SystemClock();
    }

    public function push(string $jobName, array $payload, ?PushOptions $options = null): string
    {
        $options = PushOptions::from($options);
        $now = $this->clock->now();
        $id = IdGenerator::uuid4();

        $envelope = new JobEnvelope(
            id: $id,
            queue: $options->queue ?? $this->defaultQueue,
            jobName: $jobName,
            payload: $payload,
            attempts: 0,
            maxAttempts: max(1, $options->maxAttempts ?? $this->defaultMaxAttempts),
            availableAt: $now + max(0, $options->delaySeconds),
            createdAt: $now,
        );

        $this->jobs[$id] = ['envelope' => $envelope, 'reservedAt' => null];
        $this->pushed[] = $envelope;

        return $id;
    }

    public function reserve(string $queue = 'default', int $waitSeconds = 0): ?JobEnvelope
    {
        $now = $this->clock->now();

        foreach ($this->jobs as $id => $job) {
            $envelope = $job['envelope'];
            if ($envelope->queue !== $queue || $envelope->availableAt > $now) {
                continue;
            }
            $reserved = $job['reservedAt'];
            if ($reserved !== null && $reserved > $now - $this->visibilityTimeout) {
                continue;
            }

            $reservedEnvelope = $envelope->withAttempts($envelope->attempts + 1)->withDriverMeta(['reserved_at' => $now]);
            $this->jobs[$id] = ['envelope' => $reservedEnvelope, 'reservedAt' => $now];

            return $reservedEnvelope;
        }

        return null;
    }

    public function ack(JobEnvelope $envelope): void
    {
        if ($this->ownsReservation($envelope)) {
            unset($this->jobs[$envelope->id]);
            $this->acked[] = $envelope;
        }
    }

    public function release(JobEnvelope $envelope, int $delaySeconds = 0): void
    {
        if (!$this->ownsReservation($envelope)) {
            return;
        }

        $current = $this->jobs[$envelope->id]['envelope'];
        $released = new JobEnvelope(
            id: $current->id,
            queue: $current->queue,
            jobName: $current->jobName,
            payload: $current->payload,
            attempts: $current->attempts,
            maxAttempts: $current->maxAttempts,
            availableAt: $this->clock->now() + max(0, $delaySeconds),
            createdAt: $current->createdAt,
        );
        $this->jobs[$envelope->id] = ['envelope' => $released, 'reservedAt' => null];
        $this->released[] = ['envelope' => $envelope, 'delay' => max(0, $delaySeconds)];
    }

    public function fail(JobEnvelope $envelope, Throwable $exception): void
    {
        if (!$this->ownsReservation($envelope)) {
            return;
        }
        unset($this->jobs[$envelope->id]);
        $this->failed[] = ['envelope' => $envelope, 'exception' => $exception];
    }

    public function touch(JobEnvelope $envelope, ?int $seconds = null): bool
    {
        if (!$this->ownsReservation($envelope)) {
            return false;
        }
        $seconds = max(1, $seconds ?? $this->visibilityTimeout);
        $this->jobs[$envelope->id]['reservedAt'] = $this->clock->now() - $this->visibilityTimeout + $seconds;

        return true;
    }

    /**
     * attempts is incremented on every reservation, so it identifies the current reservation.
     */
    private function ownsReservation(JobEnvelope $envelope): bool
    {
        $job = $this->jobs[$envelope->id] ?? null;

        return $job !== null
            && $job['reservedAt'] !== null
            && $job['envelope']->attempts === $envelope->attempts;
    }

    /** @return list<JobEnvelope> */
    public function pushed(): array
    {
        return $this->pushed;
    }

    /** @return list<JobEnvelope> */
    public function acked(): array
    {
        return $this->acked;
    }

    /** @return list<array{envelope: JobEnvelope, exception: Throwable}> */
    public function failed(): array
    {
        return $this->failed;
    }

    /** @return list<array{envelope: JobEnvelope, delay: int}> */
    public function released(): array
    {
        return $this->released;
    }

    /**
     * Jobs still in the queue (waiting or reserved).
     *
     * @return list<JobEnvelope>
     */
    public function pending(): array
    {
        return array_values(array_map(static fn (array $job): JobEnvelope => $job['envelope'], $this->jobs));
    }

    public function clear(): void
    {
        $this->jobs = [];
        $this->pushed = [];
        $this->acked = [];
        $this->failed = [];
        $this->released = [];
    }
}
