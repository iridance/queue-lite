<?php

declare(strict_types=1);

namespace Irice\QueueLite\Contract;

use Irice\QueueLite\Exception\HandlerNotFoundException;

interface HandlerResolverInterface
{
    /**
     * @throws HandlerNotFoundException when no handler can be resolved for the job name.
     */
    public function resolve(string $jobName): JobHandlerInterface;
}
