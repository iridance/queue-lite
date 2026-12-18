<?php

declare(strict_types=1);

namespace Irice\QueueLite\Message;

final readonly class PushOptions
{
    public function __construct(
        public ?string $queue = null,
        public int $delaySeconds = 0,
        public ?int $maxAttempts = null,
        public ?string $deduplicationId = null,
        public ?string $messageGroupId = null,
    ) {
    }

    public static function from(?self $options): self
    {
        return $options ?? new self();
    }

    public function withQueue(?string $queue): self
    {
        return new self($queue, $this->delaySeconds, $this->maxAttempts, $this->deduplicationId, $this->messageGroupId);
    }

    public function withDelaySeconds(int $delaySeconds): self
    {
        return new self($this->queue, max(0, $delaySeconds), $this->maxAttempts, $this->deduplicationId, $this->messageGroupId);
    }

    public function withMaxAttempts(?int $maxAttempts): self
    {
        return new self($this->queue, $this->delaySeconds, $maxAttempts, $this->deduplicationId, $this->messageGroupId);
    }

    /**
     * SQS FIFO queues only.
     */
    public function withDeduplicationId(?string $deduplicationId): self
    {
        return new self($this->queue, $this->delaySeconds, $this->maxAttempts, $deduplicationId, $this->messageGroupId);
    }

    /**
     * SQS FIFO queues only.
     */
    public function withMessageGroupId(?string $messageGroupId): self
    {
        return new self($this->queue, $this->delaySeconds, $this->maxAttempts, $this->deduplicationId, $messageGroupId);
    }
}
