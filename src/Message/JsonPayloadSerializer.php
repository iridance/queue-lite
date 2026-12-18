<?php

declare(strict_types=1);

namespace Irice\QueueLite\Message;

use JsonException;
use Irice\QueueLite\Contract\PayloadSerializerInterface;
use Irice\QueueLite\Exception\QueueException;

final class JsonPayloadSerializer implements PayloadSerializerInterface
{
    public function serialize(array $payload): string
    {
        try {
            return json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $e) {
            throw new QueueException('Unable to encode job payload as JSON: ' . $e->getMessage(), 0, $e);
        }
    }

    public function deserialize(string $serialized): array
    {
        if ($serialized === '') {
            return [];
        }

        try {
            $data = json_decode($serialized, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new QueueException('Unable to decode job payload JSON: ' . $e->getMessage(), 0, $e);
        }

        if (!is_array($data)) {
            return ['value' => $data];
        }

        /** @var array<string, mixed> $data */
        return $data;
    }
}
