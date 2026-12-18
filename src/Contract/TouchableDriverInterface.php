<?php

declare(strict_types=1);

namespace Irice\QueueLite\Contract;

use Irice\QueueLite\Message\JobEnvelope;

/**
 * Drivers whose reservations expire after a visibility timeout and can be extended
 * while a long-running job is still being processed (a "heartbeat").
 *
 * Implemented by {@see \Irice\QueueLite\Driver\DbDriver}, {@see \Irice\QueueLite\Driver\SqsDriver}
 * and {@see \Irice\QueueLite\Driver\InMemoryDriver}.
 */
interface TouchableDriverInterface
{
    /**
     * Keep a reserved job invisible to other workers for at least $seconds more seconds
     * (default: the driver's visibility timeout), counted from now.
     *
     * Returns false when the reservation has been lost (the job was already acked, released,
     * failed, or re-reserved by another worker after the visibility timeout expired). A handler
     * receiving false should stop working on the job, because another worker may process it.
     */
    public function touch(JobEnvelope $envelope, ?int $seconds = null): bool;
}
