<?php

declare(strict_types=1);

namespace Irice\QueueLite\Tests;

use Aws\Result;
use Aws\Sqs\SqsClient;
use PHPUnit\Framework\TestCase;
use Irice\QueueLite\Driver\SqsDriver;
use Irice\QueueLite\Message\JobEnvelope;
use Irice\QueueLite\Message\PushOptions;

final class SqsDriverTest extends TestCase
{
    private const URL = 'https://sqs.ap-northeast-1.amazonaws.com/123/jobs';

    /** @var list<array{method: string, args: array<string, mixed>}> */
    private array $calls = [];

    /** @var array<string, mixed> */
    private array $receiveResult = [];

    private function client(): SqsClient
    {
        $test = $this;
        return new class($test) extends SqsClient {
            public function __construct(private readonly SqsDriverTest $test)
            {
            }

            public function __call($name, array $args)
            {
                return $this->test->record((string) $name, $args[0] ?? []);
            }
        };
    }

    /**
     * @param array<string, mixed> $args
     */
    public function record(string $name, array $args): Result
    {
        $this->calls[] = ['method' => $name, 'args' => $args];

        return new Result($name === 'receiveMessage' ? $this->receiveResult : ['MessageId' => 'm-1']);
    }

    private function driver(bool $deleteOnFail = false): SqsDriver
    {
        return new SqsDriver($this->client(), defaultQueueUrl: self::URL, deleteOnFail: $deleteOnFail);
    }

    /**
     * @return array<string, mixed>
     */
    private function lastCall(string $method): array
    {
        $calls = array_values(array_filter($this->calls, static fn (array $c): bool => $c['method'] === $method));
        self::assertNotSame([], $calls, "No {$method} call recorded");

        return $calls[count($calls) - 1]['args'];
    }

    public function testPushSendsBodyAndClampsDelay(): void
    {
        $id = $this->driver()->push('order-webhook', ['topic' => 'orders/create'], new PushOptions(delaySeconds: 5000, maxAttempts: 4));
        self::assertSame('m-1', $id);

        $args = $this->lastCall('sendMessage');
        self::assertSame(self::URL, $args['QueueUrl']);
        self::assertSame(900, $args['DelaySeconds']);
        $body = json_decode($args['MessageBody'], true);
        self::assertSame('order-webhook', $body['job_name']);
        self::assertSame(['topic' => 'orders/create'], $body['payload']);
        self::assertSame(4, $body['max_attempts']);
    }

    public function testPushFifoAttributes(): void
    {
        $driver = new SqsDriver($this->client(), ['orders' => self::URL . '.fifo']);
        $driver->push('job', [], new PushOptions(queue: 'orders', delaySeconds: 10, deduplicationId: 'dedup-1', messageGroupId: 'g1'));

        $args = $this->lastCall('sendMessage');
        self::assertSame(self::URL . '.fifo', $args['QueueUrl']);
        self::assertSame('g1', $args['MessageGroupId']);
        self::assertSame('dedup-1', $args['MessageDeduplicationId']);
        self::assertArrayNotHasKey('DelaySeconds', $args);
    }

    public function testQueueUrlMapAndPrefix(): void
    {
        $driver = new SqsDriver($this->client(), ['mail' => 'https://x/mail'], null, 'https://prefix');
        self::assertSame('https://x/mail', $driver->resolveQueueUrl('mail'));
        self::assertSame('https://prefix/other', $driver->resolveQueueUrl('other'));
    }

    public function testReserveUsesLongPollingAndReceiveCount(): void
    {
        $this->receiveResult = ['Messages' => [[
            'MessageId' => 'mid-9',
            'ReceiptHandle' => 'rh-9',
            'Body' => json_encode(['job_name' => 'notify', 'payload' => ['x' => 1], 'max_attempts' => 5, 'created_at' => 100]),
            'Attributes' => ['ApproximateReceiveCount' => '3'],
        ]]];

        $job = $this->driver()->reserve('default', 15);
        self::assertNotNull($job);

        $args = $this->lastCall('receiveMessage');
        self::assertSame(15, $args['WaitTimeSeconds']);
        self::assertSame(1, $args['MaxNumberOfMessages']);
        self::assertContains('ApproximateReceiveCount', $args['AttributeNames']);

        self::assertSame('mid-9', $job->id);
        self::assertSame('notify', $job->jobName);
        self::assertSame(['x' => 1], $job->payload);
        self::assertSame(3, $job->attempts);
        self::assertSame(5, $job->maxAttempts);
        self::assertSame('rh-9', $job->driverMeta['receipt_handle']);
    }

    public function testReserveReturnsNullWhenEmpty(): void
    {
        $this->receiveResult = [];
        self::assertNull($this->driver()->reserve('default', 99));
        self::assertSame(20, $this->lastCall('receiveMessage')['WaitTimeSeconds']);
    }

    private function envelope(): JobEnvelope
    {
        return new JobEnvelope('mid', 'default', 'job', [], 1, 3, 0, 0, ['receipt_handle' => 'rh', 'queue_url' => self::URL]);
    }

    public function testAckDeletesMessage(): void
    {
        $this->driver()->ack($this->envelope());
        $args = $this->lastCall('deleteMessage');
        self::assertSame('rh', $args['ReceiptHandle']);
        self::assertSame(self::URL, $args['QueueUrl']);
    }

    public function testReleaseChangesVisibility(): void
    {
        $this->driver()->release($this->envelope(), 45);
        $args = $this->lastCall('changeMessageVisibility');
        self::assertSame('rh', $args['ReceiptHandle']);
        self::assertSame(45, $args['VisibilityTimeout']);
    }

    public function testFailKeepsMessageForDlqByDefault(): void
    {
        $this->driver()->fail($this->envelope(), new \RuntimeException('x'));
        self::assertSame([], $this->calls);
    }

    public function testFailDeletesWhenConfigured(): void
    {
        $this->driver(true)->fail($this->envelope(), new \RuntimeException('x'));
        self::assertSame('rh', $this->lastCall('deleteMessage')['ReceiptHandle']);
    }
}
