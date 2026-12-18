<?php

declare(strict_types=1);

namespace Irice\QueueLite\Tests;

use PHPUnit\Framework\TestCase;
use Yiisoft\Db\Connection\ConnectionInterface;
use Irice\QueueLite\Tests\Support\TestConnections;
use Irice\QueueLite\Driver\DbDriver;
use Irice\QueueLite\Message\PushOptions;
use Irice\QueueLite\Tests\Support\FakeClock;

final class DbDriverTest extends TestCase
{
    private ConnectionInterface $db;
    private FakeClock $clock;
    private DbDriver $driver;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('pdo_sqlite not available');
        }
        $this->db = TestConnections::sqliteMemory();
        $this->db->createCommand(<<<'SQL'
CREATE TABLE queue_jobs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    queue VARCHAR(128) NOT NULL DEFAULT 'default',
    job_name VARCHAR(255) NOT NULL,
    payload TEXT NOT NULL,
    attempts INTEGER NOT NULL DEFAULT 0,
    max_attempts INTEGER NOT NULL DEFAULT 3,
    available_at BIGINT NOT NULL,
    reserved_at BIGINT NULL,
    created_at BIGINT NOT NULL
)
SQL)->execute();
        $this->db->createCommand(<<<'SQL'
CREATE TABLE queue_failed_jobs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    queue VARCHAR(128) NOT NULL DEFAULT 'default',
    job_name VARCHAR(255) NOT NULL,
    payload TEXT NOT NULL,
    attempts INTEGER NOT NULL DEFAULT 0,
    max_attempts INTEGER NOT NULL DEFAULT 3,
    exception TEXT NULL,
    failed_at BIGINT NOT NULL
)
SQL)->execute();

        $this->clock = new FakeClock();
        $this->driver = new DbDriver($this->db, visibilityTimeout: 100, clock: $this->clock);
    }

    private function countRows(string $table): int
    {
        return (int) $this->db->createCommand("SELECT COUNT(*) FROM {$table}")->queryScalar();
    }

    public function testPushAndReserveAndAck(): void
    {
        $id = $this->driver->push('send-line', ['user' => 'U1'], new PushOptions(queue: 'notify', maxAttempts: 5));
        self::assertSame('1', $id);
        self::assertNull($this->driver->reserve('default'));

        $job = $this->driver->reserve('notify');
        self::assertNotNull($job);
        self::assertSame('1', $job->id);
        self::assertSame('send-line', $job->jobName);
        self::assertSame(['user' => 'U1'], $job->payload);
        self::assertSame(1, $job->attempts);
        self::assertSame(5, $job->maxAttempts);

        // reserved job is not reservable by another worker
        self::assertNull($this->driver->reserve('notify'));

        $this->driver->ack($job);
        self::assertSame(0, $this->countRows('queue_jobs'));
    }

    public function testDelayedJobIsNotAvailableUntilAvailableAt(): void
    {
        $this->driver->push('job', [], new PushOptions(delaySeconds: 60));
        self::assertNull($this->driver->reserve());

        $row = $this->db->createCommand('SELECT available_at, created_at FROM queue_jobs')->queryOne();
        self::assertSame(60, (int) $row['available_at'] - (int) $row['created_at']);

        $this->clock->advance(60);
        self::assertNotNull($this->driver->reserve());
    }

    public function testReleaseMakesJobAvailableAfterDelayAndKeepsAttempts(): void
    {
        $this->driver->push('job', []);
        $job = $this->driver->reserve();
        self::assertNotNull($job);

        $this->driver->release($job, 10);
        self::assertNull($this->driver->reserve());

        $this->clock->advance(10);
        $again = $this->driver->reserve();
        self::assertNotNull($again);
        self::assertSame(2, $again->attempts);
    }

    public function testStaleReservationIsRecovered(): void
    {
        $this->driver->push('job', []);
        $job = $this->driver->reserve();
        self::assertNotNull($job);

        $this->clock->advance(50);
        self::assertNull($this->driver->reserve());

        $this->clock->advance(51);
        $recovered = $this->driver->reserve();
        self::assertNotNull($recovered);
        self::assertSame($job->id, $recovered->id);
        self::assertSame(2, $recovered->attempts);
    }

    public function testStaleWorkerCannotAckReReservedJob(): void
    {
        $this->driver->push('job', []);
        $stale = $this->driver->reserve();
        self::assertNotNull($stale);

        $this->clock->advance(101);
        $fresh = $this->driver->reserve();
        self::assertNotNull($fresh);

        $this->driver->ack($stale);
        self::assertSame(1, $this->countRows('queue_jobs'));

        $this->driver->ack($fresh);
        self::assertSame(0, $this->countRows('queue_jobs'));
    }

    public function testFailMovesJobToFailedTable(): void
    {
        $this->driver->push('job', ['a' => 1]);
        $job = $this->driver->reserve();
        self::assertNotNull($job);

        $this->driver->fail($job, new \RuntimeException('kaboom'));

        self::assertSame(0, $this->countRows('queue_jobs'));
        self::assertSame(1, $this->countRows('queue_failed_jobs'));

        $failed = $this->driver->listFailed();
        self::assertCount(1, $failed);
        self::assertSame('job', $failed[0]['job_name']);
        self::assertSame(['a' => 1], $failed[0]['payload']);
        self::assertSame(1, $failed[0]['attempts']);
        self::assertStringContainsString('kaboom', (string) $failed[0]['exception']);
    }

    public function testRetryAndDeleteFailed(): void
    {
        foreach (['a', 'b'] as $name) {
            $this->driver->push($name, ['n' => $name]);
            $job = $this->driver->reserve();
            self::assertNotNull($job);
            $this->driver->fail($job, new \RuntimeException('x'));
        }
        $failed = $this->driver->listFailed();
        self::assertCount(2, $failed);

        $newId = $this->driver->retryFailed((string) $failed[0]['id']);
        self::assertNotNull($newId);
        self::assertSame(1, $this->countRows('queue_jobs'));
        self::assertSame(1, $this->countRows('queue_failed_jobs'));

        $job = $this->driver->reserve();
        self::assertNotNull($job);
        self::assertSame(0 + 1, $job->attempts);

        self::assertNull($this->driver->retryFailed('999'));

        $remaining = $this->driver->listFailed();
        self::assertTrue($this->driver->deleteFailed((string) $remaining[0]['id']));
        self::assertSame(0, $this->countRows('queue_failed_jobs'));
        self::assertFalse($this->driver->deleteFailed('12345'));
    }

    public function testRetryAllFailed(): void
    {
        foreach (['a', 'b'] as $name) {
            $this->driver->push($name, []);
            $job = $this->driver->reserve();
            self::assertNotNull($job);
            $this->driver->fail($job, new \RuntimeException('x'));
        }
        self::assertSame(2, $this->driver->retryAllFailed());
        self::assertSame(2, $this->countRows('queue_jobs'));
        self::assertSame(0, $this->countRows('queue_failed_jobs'));
    }

    public function testPgsqlReserveSqlUsesSkipLocked(): void
    {
        $sql = $this->driver->pgsqlReserveSql();
        self::assertStringContainsString('FOR UPDATE SKIP LOCKED', $sql);
        self::assertStringContainsString('RETURNING *', $sql);
        self::assertStringContainsString('reserved_at <= :stale', $sql);
    }

    public function testMysqlReserveSqlUsesSkipLocked(): void
    {
        $sql = $this->driver->mysqlReserveSelectSql();
        self::assertStringContainsString('FOR UPDATE SKIP LOCKED', $sql);
        self::assertStringContainsString('reserved_at <= :stale', $sql);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function mysqlVersions(): iterable
    {
        yield 'MySQL 5.7' => ['5.7.44-log', false];
        yield 'MySQL 8.0.0' => ['8.0.0-dmr', false];
        yield 'MySQL 8.0.1' => ['8.0.1-dmr', true];
        yield 'MySQL 8.4' => ['8.4.3', true];
        yield 'MariaDB 10.5' => ['10.5.27-MariaDB', false];
        yield 'MariaDB 10.6' => ['10.6.3-MariaDB-1:10.6.3+maria~focal', true];
        yield 'MariaDB 11 with 5.5.5 prefix' => ['5.5.5-11.4.4-MariaDB-ubu2404', true];
        yield 'MariaDB 10.4 with 5.5.5 prefix' => ['5.5.5-10.4.34-MariaDB', false];
        yield 'garbage' => ['unknown', false];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('mysqlVersions')]
    public function testMysqlVersionDetection(string $version, bool $expected): void
    {
        self::assertSame($expected, DbDriver::mysqlVersionSupportsSkipLocked($version));
    }

    public function testInvalidTableNameRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new DbDriver($this->db, 'queue_jobs; DROP TABLE x');
    }
}
