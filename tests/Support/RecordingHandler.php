<?php

declare(strict_types=1);

namespace Irice\QueueLite\Tests\Support;

use Irice\QueueLite\Contract\JobHandlerInterface;
use Irice\QueueLite\Message\JobEnvelope;

final class RecordingHandler implements JobHandlerInterface
{
    /** @var list<JobEnvelope> */
    public array $handled = [];

    public function handle(JobEnvelope $envelope): void
    {
        $this->handled[] = $envelope;
    }
}
