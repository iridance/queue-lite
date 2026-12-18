<?php

declare(strict_types=1);

namespace Irice\QueueLite\Contract;

/**
 * A serializable job message.
 *
 * By default the job name used for handler resolution is the job class name
 * (see {@see \Irice\QueueLite\Queue::pushJob()}). Implement {@see NamedJobInterface}
 * to use a custom, stable job name.
 */
interface JobInterface
{
    /**
     * Target queue name, or null to use the default queue.
     */
    public function getQueue(): ?string;

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array;

    /**
     * @param array<string, mixed> $payload
     */
    public static function fromPayload(array $payload): static;
}
