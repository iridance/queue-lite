<?php

declare(strict_types=1);

namespace Irice\QueueLite\Contract;

use Irice\QueueLite\Message\JobEnvelope;

interface JobHandlerInterface
{
    /**
     * Process the job. Throw any \Throwable to signal failure (the worker
     * will retry or move the job to the failed store).
     */
    public function handle(JobEnvelope $envelope): void;
}
