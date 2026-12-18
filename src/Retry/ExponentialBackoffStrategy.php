<?php

declare(strict_types=1);

namespace Irice\QueueLite\Retry;

use InvalidArgumentException;
use Irice\QueueLite\Contract\RetryStrategyInterface;

/**
 * delay = min(maxDelay, baseDelay * multiplier^(attempts - 1)), optionally with +/- jitter.
 */
final class ExponentialBackoffStrategy implements RetryStrategyInterface
{
    /**
     * @param float $jitter Jitter ratio 0..1 (e.g. 0.2 = +/-20%).
     */
    public function __construct(
        private readonly int $baseDelay = 5,
        private readonly float $multiplier = 2.0,
        private readonly int $maxDelay = 3600,
        private readonly float $jitter = 0.0,
    ) {
        if ($baseDelay < 0 || $maxDelay < 0) {
            throw new InvalidArgumentException('Delays must be >= 0.');
        }
        if ($multiplier < 1.0) {
            throw new InvalidArgumentException('Multiplier must be >= 1.');
        }
        if ($jitter < 0.0 || $jitter > 1.0) {
            throw new InvalidArgumentException('Jitter must be between 0 and 1.');
        }
    }

    public function delayFor(int $attempts): int
    {
        $attempts = max(1, $attempts);
        $delay = $this->baseDelay * ($this->multiplier ** ($attempts - 1));
        $delay = min((float) $this->maxDelay, $delay);

        if ($this->jitter > 0.0 && $delay > 0) {
            $factor = 1.0 + $this->jitter * (random_int(-1000, 1000) / 1000);
            $delay = min((float) $this->maxDelay, $delay * $factor);
        }

        return (int) max(0, round($delay));
    }
}
