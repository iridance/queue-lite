<?php

declare(strict_types=1);

namespace Irice\QueueLite\Exception;

final class HandlerNotFoundException extends QueueException
{
    public static function forJob(string $jobName): self
    {
        return new self(sprintf(
            'No handler found for job "%s". Map it in the handler map or make the job name a class implementing %s.',
            $jobName,
            \Irice\QueueLite\Contract\JobHandlerInterface::class,
        ));
    }
}
