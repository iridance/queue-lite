<?php

declare(strict_types=1);

namespace Irice\QueueLite\Driver;

use Throwable;
use Irice\QueueLite\Contract\ClockInterface;
use Irice\QueueLite\Contract\DriverInterface;
use Irice\QueueLite\Contract\HandlerResolverInterface;
use Irice\QueueLite\Message\JobEnvelope;
use Irice\QueueLite\Message\PushOptions;
use Irice\QueueLite\Support\IdGenerator;
use Irice\QueueLite\Support\SystemClock;

/**
 * Runs the job handler immediately, in-process, when the job is pushed.
 * Useful for local development and tests. Delay options are ignored.
 * Handler exceptions propagate to the caller.
 */
final class SyncDriver implements DriverInterface
{
    /** @var list<JobEnvelope> */
    private array $handled = [];

    private readonly ClockInterface $clock;

    public function __construct(
        private readonly HandlerResolverInterface $resolver,
        private readonly int $defaultMaxAttempts = 3,
        private readonly string $defaultQueue = 'default',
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
            attempts: 1,
            maxAttempts: max(1, $options->maxAttempts ?? $this->defaultMaxAttempts),
            availableAt: $now,
            createdAt: $now,
        );

        $this->resolver->resolve($jobName)->handle($envelope);
        $this->handled[] = $envelope;

        return $id;
    }

    public function reserve(string $queue = 'default', int $waitSeconds = 0): ?JobEnvelope
    {
        return null;
    }

    public function ack(JobEnvelope $envelope): void
    {
    }

    public function release(JobEnvelope $envelope, int $delaySeconds = 0): void
    {
    }

    public function fail(JobEnvelope $envelope, Throwable $exception): void
    {
    }

    /**
     * Envelopes executed successfully so far.
     *
     * @return list<JobEnvelope>
     */
    public function handled(): array
    {
        return $this->handled;
    }
}
