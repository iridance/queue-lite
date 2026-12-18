<?php

declare(strict_types=1);

namespace Irice\QueueLite\Contract;

interface ClockInterface
{
    /**
     * Current Unix timestamp in seconds.
     */
    public function now(): int;

    /**
     * Sleep for the given number of seconds (may be fractional).
     */
    public function sleep(float $seconds): void;
}
