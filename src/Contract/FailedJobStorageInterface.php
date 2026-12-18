<?php

declare(strict_types=1);

namespace Irice\QueueLite\Contract;

/**
 * Drivers that persist permanently failed jobs (currently {@see \Irice\QueueLite\Driver\DbDriver}).
 */
interface FailedJobStorageInterface
{
    /**
     * @return list<array<string, mixed>>
     */
    public function listFailed(?string $queue = null, int $limit = 100): array;

    /**
     * Move a failed job back to the queue. Returns the new job ID, or null if not found.
     */
    public function retryFailed(string $id): ?string;

    /**
     * Move all failed jobs (optionally of one queue) back to the queue. Returns the number moved.
     */
    public function retryAllFailed(?string $queue = null): int;

    public function deleteFailed(string $id): bool;

    public function clearFailed(?string $queue = null): int;
}
