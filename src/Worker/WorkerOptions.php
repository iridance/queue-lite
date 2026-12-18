<?php

declare(strict_types=1);

namespace Irice\QueueLite\Worker;

final readonly class WorkerOptions
{
    /**
     * @param int $sleepSeconds Seconds to sleep when no job was reserved.
     * @param int|null $maxJobs Stop after processing this many jobs (null = unlimited).
     * @param int|null $maxTimeSeconds Stop after running this many seconds (null = unlimited).
     * @param int|null $memoryLimitMb Stop when memory usage exceeds this many MB (null = unlimited).
     * @param int $waitSeconds Long-poll wait passed to DriverInterface::reserve().
     * @param bool $stopWhenEmpty Stop as soon as reserve() returns null (drain mode, used by queue:run).
     */
    public function __construct(
        public int $sleepSeconds = 3,
        public ?int $maxJobs = null,
        public ?int $maxTimeSeconds = null,
        public ?int $memoryLimitMb = null,
        public int $waitSeconds = 0,
        public bool $stopWhenEmpty = false,
    ) {
    }
}
