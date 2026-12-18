<?php

declare(strict_types=1);

namespace Irice\QueueLite\Contract;

interface PayloadSerializerInterface
{
    /**
     * @param array<string, mixed> $payload
     */
    public function serialize(array $payload): string;

    /**
     * @return array<string, mixed>
     */
    public function deserialize(string $serialized): array;
}
