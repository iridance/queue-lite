<?php

declare(strict_types=1);

namespace Irice\QueueLite\Tests\Support;

use Irice\QueueLite\Contract\ClockInterface;

final class FakeClock implements ClockInterface
{
    public float $slept = 0.0;

    public function __construct(public int $time = 1_800_000_000)
    {
    }

    public function now(): int
    {
        return $this->time;
    }

    public function sleep(float $seconds): void
    {
        $this->slept += $seconds;
        $this->time += (int) ceil($seconds);
    }

    public function advance(int $seconds): void
    {
        $this->time += $seconds;
    }
}
