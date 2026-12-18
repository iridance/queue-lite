<?php

declare(strict_types=1);

namespace Irice\QueueLite\Contract;

interface RetryStrategyInterface
{
    /**
     * Delay in seconds before the next attempt.
     *
     * @param int $attempts Number of attempts already made (>= 1).
     */
    public function delayFor(int $attempts): int;
}
