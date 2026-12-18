<?php

declare(strict_types=1);

namespace Irice\QueueLite\Tests;

use Aws\Command;
use Aws\Sqs\Exception\SqsException;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Yiisoft\Db\Connection\ConnectionInterface;
use Irice\QueueLite\Driver\DbDriver;
use Irice\QueueLite\Driver\InMemoryDriver;
use Irice\QueueLite\Driver\SqsDriver;
use Irice\QueueLite\Driver\SyncDriver;
use Irice\QueueLite\Handler\ContainerHandlerResolver;
use Irice\QueueLite\Message\JobEnvelope;
use Irice\QueueLite\Message\PushOptions;
use Irice\QueueLite\Queue;
use Irice\QueueLite\Tests\Support\FakeClock;
use Irice\QueueLite\Tests\Support\FakeSqsClient;
use Irice\QueueLite\Tests\Support\RecordingHandler;
use Irice\QueueLite\Tests\Support\TestConnections;

final class HeartbeatTest extends TestCase
{
    private function sqliteDriver(FakeClock $clock, ?ConnectionInterface &$db = null): DbDriver
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('pdo_sqlite not available');
        }
        $db = TestConnections::sqliteMemory();
        $db->createCommand('CREATE TABLE queue_jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, queue VARCHAR(128) NOT NULL DEFAULT \'default\', job_name VARCHAR(255) NOT NULL, payload TEXT NOT NULL, attempts INTEGER NOT NULL DEFAULT 0, max_attempts INTEGER NOT NULL DEFAULT 3, available_at BIGINT NOT NULL, reserved_at BIGINT NULL, created_at BIGINT NOT NULL)')->execute();
        $db->createCommand('CREATE TABLE queue_failed_jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, queue VARCHAR(128) NOT NULL DEFAULT \'default\', job_name VARCHAR(255) NOT NULL, payload TEXT NOT NULL, attempts INTEGER NOT NULL DEFAULT 0, max_attempts INTEGER NOT NULL DEFAULT 3, exception TEXT NULL, failed_at BIGINT NOT NULL)')->execute();

        return new DbDriver($db, visibilityTimeout: 100, clock: $clock);
    }

    public function testDbTouchKeepsLongJobReservedAndAckStillWorks(): void
    {
        $clock = new FakeClock();
        $driver = $this->sqliteDriver($clock, $db);
        $driver->push('long', []);
        $job = $driver->reserve();
        self::assertNotNull($job);

        // Without a heartbeat the job would be stale after 100s.
        $clock->advance(90);
        self::assertTrue($driver->touch($job));
        $clock->advance(90);
        self::assertNull($driver->reserve(), 'touched job must stay reserved');

        self::assertTrue($driver->touch($job, 500));
        $clock->advance(499);
        self::assertNull($driver->reserve());

        $driver->ack($job);
        self::assertSame(0, (int) $db->createCommand('SELECT COUNT(*) FROM queue_jobs')->queryScalar());
    }

    public function testDbTouchReturnsFalseAfterReservationIsTakenOver(): void
    {
        $clock = new FakeClock();
        $driver = $this->sqliteDriver($clock, $db);
        $driver->push('long', []);
        $stale = $driver->reserve();
        self::assertNotNull($stale);

        $clock->advance(101);
        $fresh = $driver->reserve();
        self::assertNotNull($fresh);

        self::assertFalse($driver->touch($stale));
        $driver->release($stale, 0);
        $driver->fail($stale, new RuntimeException('late'));
        self::assertSame(0, (int) $db->createCommand('SELECT COUNT(*) FROM queue_failed_jobs')->queryScalar());

        $row = $db->createCommand('SELECT reserved_at, attempts FROM queue_jobs')->queryOne();
        self::assertNotNull($row['reserved_at'], 'stale worker must not release the new reservation');
        self::assertSame(2, (int) $row['attempts']);

        self::assertTrue($driver->touch($fresh));
    }

    public function testDbAckAfterReleaseIsIgnored(): void
    {
        $clock = new FakeClock();
        $driver = $this->sqliteDriver($clock, $db);
        $driver->push('job', []);
        $job = $driver->reserve();
        self::assertNotNull($job);

        $driver->release($job, 10);
        $driver->ack($job);
        self::assertSame(1, (int) $db->createCommand('SELECT COUNT(*) FROM queue_jobs')->queryScalar());
        self::assertFalse($driver->touch($job));
    }

    public function testFailedJobKeepsMaxAttemptsWhenRetried(): void
    {
        $clock = new FakeClock();
        $driver = $this->sqliteDriver($clock);
        $driver->push('job', [], new PushOptions(maxAttempts: 7));
        $job = $driver->reserve();
        self::assertNotNull($job);
        $driver->fail($job, new RuntimeException('x'));

        $failed = $driver->listFailed();
        self::assertSame(7, $failed[0]['max_attempts']);

        self::assertNotNull($driver->retryFailed($failed[0]['id']));
        $again = $driver->reserve();
        self::assertNotNull($again);
        self::assertSame(7, $again->maxAttempts);
        self::assertSame(1, $again->attempts);
    }

    public function testInvalidFailedIdsAreRejectedWithoutQuerying(): void
    {
        $driver = $this->sqliteDriver(new FakeClock());
        self::assertNull($driver->retryFailed('abc'));
        self::assertNull($driver->retryFailed('0'));
        self::assertFalse($driver->deleteFailed('1 OR 1=1'));
    }

    public function testInMemoryTouchAndOwnership(): void
    {
        $clock = new FakeClock();
        $driver = new InMemoryDriver(visibilityTimeout: 100, clock: $clock);
        $driver->push('long', []);
        $job = $driver->reserve();
        self::assertNotNull($job);

        $clock->advance(90);
        self::assertTrue($driver->touch($job));
        $clock->advance(90);
        self::assertNull($driver->reserve());

        $clock->advance(11);
        $fresh = $driver->reserve();
        self::assertNotNull($fresh);
        self::assertFalse($driver->touch($job));

        $driver->ack($job);
        self::assertSame([], $driver->acked(), 'stale ack must be ignored');
        $driver->ack($fresh);
        self::assertCount(1, $driver->acked());
    }

    public function testSqsTouchChangesVisibility(): void
    {
        $client = new FakeSqsClient();
        $driver = new SqsDriver($client, defaultQueueUrl: 'https://sqs.example/1/jobs', visibilityTimeout: 60);
        $envelope = $this->sqsEnvelope();

        self::assertTrue($driver->touch($envelope));
        self::assertTrue($driver->touch($envelope, 99999));

        $calls = $client->callsOf('changeMessageVisibility');
        self::assertSame(60, $calls[0]['VisibilityTimeout']);
        self::assertSame(SqsDriver::MAX_VISIBILITY_TIMEOUT, $calls[1]['VisibilityTimeout']);
        self::assertSame('rh-1', $calls[0]['ReceiptHandle']);
    }

    public function testSqsTouchReturnsFalseForExpiredReceiptHandle(): void
    {
        $client = new FakeSqsClient();
        $client->changeVisibilityError = new SqsException(
            'Message does not exist or is not available for visibility timeout change',
            new Command('ChangeMessageVisibility'),
            ['code' => 'InvalidParameterValue'],
        );
        $driver = new SqsDriver($client, defaultQueueUrl: 'https://sqs.example/1/jobs');

        self::assertFalse($driver->touch($this->sqsEnvelope()));
    }

    public function testSqsTouchRethrowsOtherErrors(): void
    {
        $client = new FakeSqsClient();
        $client->changeVisibilityError = new RuntimeException('network down');
        $driver = new SqsDriver($client, defaultQueueUrl: 'https://sqs.example/1/jobs');

        $this->expectException(RuntimeException::class);
        $driver->touch($this->sqsEnvelope());
    }

    public function testQueueTouchDelegatesOrReturnsTrue(): void
    {
        $clock = new FakeClock();
        $memory = new InMemoryDriver(clock: $clock);
        $queue = new Queue($memory);
        $queue->push('job');
        $job = $memory->reserve();
        self::assertNotNull($job);
        self::assertTrue($queue->touch($job));
        $memory->ack($job);
        self::assertFalse($queue->touch($job));

        $container = new class () implements ContainerInterface {
            public function get(string $id): mixed
            {
                return new RecordingHandler();
            }

            public function has(string $id): bool
            {
                return true;
            }
        };
        $sync = new Queue(new SyncDriver(new ContainerHandlerResolver($container, ['job' => RecordingHandler::class])));
        self::assertTrue($sync->touch(new JobEnvelope('x', 'default', 'job')));
    }

    private function sqsEnvelope(): JobEnvelope
    {
        return new JobEnvelope(
            id: 'm-1',
            queue: 'default',
            jobName: 'long',
            attempts: 1,
            driverMeta: ['receipt_handle' => 'rh-1', 'queue_url' => 'https://sqs.example/1/jobs'],
        );
    }
}
