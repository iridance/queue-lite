<?php

declare(strict_types=1);

namespace Irice\QueueLite\Tests\Support;

use Irice\QueueLite\Contract\JobHandlerInterface;
use Irice\QueueLite\Message\JobEnvelope;

final class FailingHandler implements JobHandlerInterface
{
    public int $calls = 0;

    public function handle(JobEnvelope $envelope): void
    {
        $this->calls++;
        throw new \RuntimeException('boom');
    }
}
