<?php

declare(strict_types=1);

namespace Irice\QueueLite\Contract;

/**
 * Optional: gives a job a stable name independent of its class name.
 */
interface NamedJobInterface extends JobInterface
{
    public function getJobName(): string;
}
