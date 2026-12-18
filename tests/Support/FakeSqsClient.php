<?php

declare(strict_types=1);

namespace Irice\QueueLite\Tests\Support;

final class FakeSqsClient
{
    /** @var list<array{method: string, args: array<string, mixed>}> */
    public array $calls = [];

    /** @var array<string, mixed> */
    public array $sendResult = ['MessageId' => 'msg-1'];

    /** @var array<string, mixed> */
    public array $receiveResult = [];

    public ?\Throwable $changeVisibilityError = null;

    public function sendMessage(array $args): array
    {
        $this->calls[] = ['method' => 'sendMessage', 'args' => $args];

        return $this->sendResult;
    }

    public function receiveMessage(array $args): array
    {
        $this->calls[] = ['method' => 'receiveMessage', 'args' => $args];

        return $this->receiveResult;
    }

    public function deleteMessage(array $args): array
    {
        $this->calls[] = ['method' => 'deleteMessage', 'args' => $args];

        return [];
    }

    public function changeMessageVisibility(array $args): array
    {
        $this->calls[] = ['method' => 'changeMessageVisibility', 'args' => $args];
        if ($this->changeVisibilityError !== null) {
            throw $this->changeVisibilityError;
        }

        return [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function callsOf(string $method): array
    {
        return array_values(array_map(
            static fn (array $c): array => $c['args'],
            array_filter($this->calls, static fn (array $c): bool => $c['method'] === $method),
        ));
    }
}
