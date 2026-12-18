<?php

declare(strict_types=1);

namespace Irice\QueueLite\Driver;

use Aws\Sqs\SqsClient;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;
use Irice\QueueLite\Contract\ClockInterface;
use Irice\QueueLite\Contract\DriverInterface;
use Irice\QueueLite\Contract\PayloadSerializerInterface;
use Irice\QueueLite\Contract\TouchableDriverInterface;
use Irice\QueueLite\Exception\QueueException;
use Irice\QueueLite\Message\JobEnvelope;
use Irice\QueueLite\Message\JsonPayloadSerializer;
use Irice\QueueLite\Message\PushOptions;
use Irice\QueueLite\Support\SystemClock;

/**
 * Amazon SQS driver (requires aws/aws-sdk-php).
 *
 * Message body: {"job_name": ..., "payload": {...}, "max_attempts": n, "created_at": ts}
 * Attempts come from SQS ApproximateReceiveCount.
 *
 * fail(): by default the message is NOT deleted, so it becomes visible again after the
 * visibility timeout and SQS moves it to the configured dead-letter queue (redrive policy)
 * once maxReceiveCount is reached. Set $deleteOnFail = true to delete it immediately instead.
 */
final class SqsDriver implements DriverInterface, TouchableDriverInterface
{
    public const MAX_DELAY_SECONDS = 900;
    public const MAX_WAIT_SECONDS = 20;
    public const MAX_VISIBILITY_TIMEOUT = 43200;

    /**
     * SQS error codes meaning the receipt handle no longer identifies an in-flight message.
     */
    private const LOST_RESERVATION_ERROR_CODES = [
        'ReceiptHandleIsInvalid',
        'InvalidParameterValue',
        'AWS.SimpleQueueService.MessageNotInflight',
        'MessageNotInflight',
    ];

    private readonly PayloadSerializerInterface $serializer;
    private readonly ClockInterface $clock;
    private readonly LoggerInterface $logger;

    /**
     * @param SqsClient|object $client An Aws\Sqs\SqsClient (or a test double exposing the same methods).
     * @param array<string, string> $queueUrlMap Logical queue name => SQS queue URL.
     * @param string|null $queueUrlPrefix If set, URL = prefix + logical queue name (for unmapped queues).
     * @param string|null $defaultQueueUrl Used when the queue is not mapped and no prefix is set.
     */
    public function __construct(
        private readonly object $client,
        private readonly array $queueUrlMap = [],
        private readonly ?string $defaultQueueUrl = null,
        private readonly ?string $queueUrlPrefix = null,
        private readonly int $visibilityTimeout = 60,
        private readonly int $defaultMaxAttempts = 3,
        private readonly string $defaultQueue = 'default',
        private readonly bool $deleteOnFail = false,
        ?PayloadSerializerInterface $serializer = null,
        ?ClockInterface $clock = null,
        ?LoggerInterface $logger = null,
    ) {
        $this->serializer = $serializer ?? new JsonPayloadSerializer();
        $this->clock = $clock ?? new SystemClock();
        $this->logger = $logger ?? new NullLogger();
    }

    public function push(string $jobName, array $payload, ?PushOptions $options = null): string
    {
        $options = PushOptions::from($options);
        $queue = $options->queue ?? $this->defaultQueue;
        $url = $this->resolveQueueUrl($queue);

        $args = [
            'QueueUrl' => $url,
            'MessageBody' => $this->serializer->serialize([
                'job_name' => $jobName,
                'payload' => $payload,
                'max_attempts' => max(1, $options->maxAttempts ?? $this->defaultMaxAttempts),
                'created_at' => $this->clock->now(),
            ]),
        ];

        $fifo = self::isFifo($url);
        if ($options->delaySeconds > 0 && !$fifo) {
            $args['DelaySeconds'] = min(self::MAX_DELAY_SECONDS, $options->delaySeconds);
        }
        if ($fifo) {
            $args['MessageGroupId'] = $options->messageGroupId ?? $jobName;
            if ($options->deduplicationId !== null) {
                $args['MessageDeduplicationId'] = $options->deduplicationId;
            }
        } else {
            if ($options->messageGroupId !== null || $options->deduplicationId !== null) {
                $this->logger->warning('queue.sqs.fifo_options_ignored', [
                    'queue' => $queue,
                    'reason' => 'MessageGroupId/MessageDeduplicationId are only sent to FIFO (.fifo) queues.',
                ]);
            }
        }

        $result = $this->call('sendMessage', $args);

        return (string) ($result['MessageId'] ?? '');
    }

    public function reserve(string $queue = 'default', int $waitSeconds = 0): ?JobEnvelope
    {
        $url = $this->resolveQueueUrl($queue);

        $result = $this->call('receiveMessage', [
            'QueueUrl' => $url,
            'MaxNumberOfMessages' => 1,
            'WaitTimeSeconds' => min(self::MAX_WAIT_SECONDS, max(0, $waitSeconds)),
            'VisibilityTimeout' => $this->visibilityTimeout,
            'AttributeNames' => ['ApproximateReceiveCount', 'SentTimestamp'],
        ]);

        $messages = $result['Messages'] ?? [];
        if (!is_array($messages) || $messages === []) {
            return null;
        }

        /** @var array<string, mixed> $message */
        $message = reset($messages);
        $body = $this->serializer->deserialize((string) ($message['Body'] ?? ''));
        $attributes = is_array($message['Attributes'] ?? null) ? $message['Attributes'] : [];

        $jobName = isset($body['job_name']) && is_string($body['job_name']) ? $body['job_name'] : '';
        $payload = isset($body['payload']) && is_array($body['payload']) ? $body['payload'] : [];
        $maxAttempts = isset($body['max_attempts']) ? (int) $body['max_attempts'] : $this->defaultMaxAttempts;
        $createdAt = isset($body['created_at'])
            ? (int) $body['created_at']
            : (isset($attributes['SentTimestamp']) ? intdiv((int) $attributes['SentTimestamp'], 1000) : 0);
        $attempts = isset($attributes['ApproximateReceiveCount']) ? (int) $attributes['ApproximateReceiveCount'] : 1;

        return new JobEnvelope(
            id: (string) ($message['MessageId'] ?? ''),
            queue: $queue,
            jobName: $jobName,
            payload: $payload,
            attempts: max(1, $attempts),
            maxAttempts: max(1, $maxAttempts),
            availableAt: $this->clock->now(),
            createdAt: $createdAt,
            driverMeta: [
                'receipt_handle' => (string) ($message['ReceiptHandle'] ?? ''),
                'queue_url' => $url,
            ],
        );
    }

    public function ack(JobEnvelope $envelope): void
    {
        $this->call('deleteMessage', [
            'QueueUrl' => $this->envelopeUrl($envelope),
            'ReceiptHandle' => $this->receiptHandle($envelope),
        ]);
    }

    public function release(JobEnvelope $envelope, int $delaySeconds = 0): void
    {
        $this->call('changeMessageVisibility', [
            'QueueUrl' => $this->envelopeUrl($envelope),
            'ReceiptHandle' => $this->receiptHandle($envelope),
            'VisibilityTimeout' => min(self::MAX_VISIBILITY_TIMEOUT, max(0, $delaySeconds)),
        ]);
    }

    public function touch(JobEnvelope $envelope, ?int $seconds = null): bool
    {
        try {
            $this->call('changeMessageVisibility', [
                'QueueUrl' => $this->envelopeUrl($envelope),
                'ReceiptHandle' => $this->receiptHandle($envelope),
                'VisibilityTimeout' => min(self::MAX_VISIBILITY_TIMEOUT, max(1, $seconds ?? $this->visibilityTimeout)),
            ]);
        } catch (Throwable $e) {
            $code = method_exists($e, 'getAwsErrorCode') ? $e->getAwsErrorCode() : null;
            if (!in_array($code, self::LOST_RESERVATION_ERROR_CODES, true)) {
                throw $e;
            }
            $this->logger->warning('queue.sqs.reservation_lost', [
                'job_id' => $envelope->id,
                'queue' => $envelope->queue,
                'job_name' => $envelope->jobName,
                'error_code' => $code,
            ]);

            return false;
        }

        return true;
    }

    public function fail(JobEnvelope $envelope, Throwable $exception): void
    {
        $this->logger->error('queue.sqs.job_failed', [
            'job_id' => $envelope->id,
            'queue' => $envelope->queue,
            'job_name' => $envelope->jobName,
            'attempts' => $envelope->attempts,
            'max_attempts' => $envelope->maxAttempts,
            'delete_on_fail' => $this->deleteOnFail,
            'exception' => $exception,
        ]);

        if ($this->deleteOnFail) {
            $this->ack($envelope);

            return;
        }

        // Leave the message untouched: it becomes visible again after the visibility
        // timeout and SQS redrive policy moves it to the DLQ after maxReceiveCount.
    }

    /**
     * Calls an SQS API operation on the client. The client is typed as object so tests and
     * applications can pass any object exposing the Aws\Sqs\SqsClient methods.
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>|\ArrayAccess<string, mixed>
     */
    private function call(string $operation, array $args): array|\ArrayAccess
    {
        $result = $this->client->{$operation}($args);

        return is_array($result) || $result instanceof \ArrayAccess ? $result : [];
    }

    public function resolveQueueUrl(string $queue): string
    {
        if (isset($this->queueUrlMap[$queue])) {
            return $this->queueUrlMap[$queue];
        }
        if (str_starts_with($queue, 'https://') || str_starts_with($queue, 'http://')) {
            return $queue;
        }
        if ($this->queueUrlPrefix !== null && $this->queueUrlPrefix !== '') {
            return rtrim($this->queueUrlPrefix, '/') . '/' . $queue;
        }
        if ($this->defaultQueueUrl !== null && $this->defaultQueueUrl !== '' && $queue === $this->defaultQueue) {
            return $this->defaultQueueUrl;
        }
        if ($this->defaultQueueUrl !== null && $this->defaultQueueUrl !== '' && $this->queueUrlMap === []) {
            return $this->defaultQueueUrl;
        }

        throw new QueueException(sprintf('No SQS queue URL configured for queue "%s".', $queue));
    }

    private function envelopeUrl(JobEnvelope $envelope): string
    {
        $url = $envelope->driverMeta['queue_url'] ?? null;

        return is_string($url) && $url !== '' ? $url : $this->resolveQueueUrl($envelope->queue);
    }

    private function receiptHandle(JobEnvelope $envelope): string
    {
        $handle = $envelope->driverMeta['receipt_handle'] ?? null;
        if (!is_string($handle) || $handle === '') {
            throw new QueueException(sprintf('Job "%s" has no SQS receipt handle.', $envelope->id));
        }

        return $handle;
    }

    public static function isFifo(string $queueUrl): bool
    {
        return str_ends_with($queueUrl, '.fifo');
    }
}
