<?php

declare(strict_types=1);

namespace Irice\QueueLite\Tests\Support;

use Irice\QueueLite\Contract\JobHandlerInterface;
use Irice\QueueLite\Contract\JobInterface;
use Irice\QueueLite\Message\JobEnvelope;

final class SelfHandledJob implements JobInterface, JobHandlerInterface
{
    /** @var list<array<string, mixed>> */
    public static array $handled = [];

    public function __construct(public readonly string $orderId = '')
    {
    }

    public function getQueue(): ?string
    {
        return 'orders';
    }

    public function toPayload(): array
    {
        return ['order_id' => $this->orderId];
    }

    public static function fromPayload(array $payload): static
    {
        return new self((string) ($payload['order_id'] ?? ''));
    }

    public function handle(JobEnvelope $envelope): void
    {
        self::$handled[] = $envelope->payload;
    }
}
