<?php

declare(strict_types=1);

namespace Irice\QueueLite\Support;

use Irice\QueueLite\Contract\ClockInterface;

final class SystemClock implements ClockInterface
{
    public function now(): int
    {
        return time();
    }

    public function sleep(float $seconds): void
    {
        if ($seconds > 0) {
            usleep((int) round($seconds * 1_000_000));
        }
    }
}
