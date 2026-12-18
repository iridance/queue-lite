<?php

declare(strict_types=1);

namespace Irice\QueueLite\Tests;

use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Migration\Informer\NullMigrationInformer;
use Yiisoft\Db\Migration\MigrationBuilder;
use Irice\QueueLite\Driver\DbDriver;
use Irice\QueueLite\Message\PushOptions;
use Irice\QueueLite\Migration\M261219000000CreateQueueTables;
use Irice\QueueLite\Tests\Support\FakeClock;
use Irice\QueueLite\Tests\Support\TestConnections;

/**
 * Real MySQL / MariaDB integration tests. Skipped unless QUEUE_LITE_MYSQL_DSN is set, e.g.
 * QUEUE_LITE_MYSQL_DSN='mysql:host=127.0.0.1;dbname=queuetest' QUEUE_LITE_MYSQL_USER=queuetest QUEUE_LITE_MYSQL_PASSWORD=...
 */
final class DbDriverMysqlTest extends TestCase
{
    private ConnectionInterface $db;
    private FakeClock $clock;
    private DbDriver $driver;

    protected function setUp(): void
    {
        $dsn = getenv('QUEUE_LITE_MYSQL_DSN');
        if ($dsn === false || $dsn === '' || !extension_loaded('pdo_mysql')) {
            self::markTestSkipped('QUEUE_LITE_MYSQL_DSN not set');
        }

        $this->db = TestConnections::mysql($dsn, self::user(), self::password());
        $this->db->createCommand('DROP TABLE IF EXISTS queue_jobs, queue_failed_jobs')->execute();
        (new M261219000000CreateQueueTables())->up(new MigrationBuilder($this->db, new NullMigrationInformer()));

        $this->clock = new FakeClock();
        $this->driver = new DbDriver($this->db, visibilityTimeout: 100, clock: $this->clock);
    }

    private static function user(): string
    {
        return (string) (getenv('QUEUE_LITE_MYSQL_USER') ?: '');
    }

    private static function password(): string
    {
        return (string) (getenv('QUEUE_LITE_MYSQL_PASSWORD') ?: '');
    }

    private function countRows(string $table): int
    {
        return (int) $this->db->createCommand("SELECT COUNT(*) FROM {$table}")->queryScalar();
    }

    public function testServerSupportsSkipLocked(): void
    {
        $version = (string) $this->db->createCommand('SELECT VERSION()')->queryScalar();
        self::assertTrue(
            DbDriver::mysqlVersionSupportsSkipLocked($version),
            "Integration tests need MySQL 8.0.1+ or MariaDB 10.6+, got {$version}",
        );
    }

    public function testMigrationIsIdempotentAndUsesInnoDb(): void
    {
        (new M261219000000CreateQueueTables())->up(new MigrationBuilder($this->db, new NullMigrationInformer()));

        $engine = $this->db->createCommand(
            "SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'queue_jobs'",
        )->queryScalar();
        self::assertSame('InnoDB', $engine);
    }

    public function testPushReserveAck(): void
    {
        $id = $this->driver->push('order.notify', ['訂單' => 'A1'], new PushOptions(queue: 'notify', maxAttempts: 4));
        self::assertNull($this->driver->reserve('default'));

        $job = $this->driver->reserve('notify');
        self::assertNotNull($job);
        self::assertSame($id, $job->id);
        self::assertSame(['訂單' => 'A1'], $job->payload);
        self::assertSame(1, $job->attempts);
        self::assertSame(4, $job->maxAttempts);
        self::assertNull($this->driver->reserve('notify'));

        $this->driver->ack($job);
        self::assertSame(0, $this->countRows('queue_jobs'));
    }

    public function testConcurrentWorkersSkipLockedRows(): void
    {
        $this->driver->push('a', []);
        $this->driver->push('b', []);

        // Another worker holds a row lock inside an open transaction.
        $other = new PDO((string) getenv('QUEUE_LITE_MYSQL_DSN'), self::user(), self::password());
        $other->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $other->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $other->beginTransaction();
        $locked = $other->query('SELECT id FROM queue_jobs ORDER BY id ASC LIMIT 1 FOR UPDATE')->fetchColumn();

        $started = microtime(true);
        $job = $this->driver->reserve();
        self::assertLessThan(1.0, microtime(true) - $started, 'reserve must not wait for the locked row');
        self::assertNotNull($job);
        self::assertNotSame((string) $locked, $job->id);
        self::assertSame('b', $job->jobName);

        self::assertNull($this->driver->reserve(), 'the only remaining row is locked and must be skipped');

        $other->rollBack();
        $after = $this->driver->reserve();
        self::assertNotNull($after);
        self::assertSame((string) $locked, $after->id);
    }

    public function testDelayReleaseStaleTouchAndFail(): void
    {
        $this->driver->push('job', ['k' => 'v'], new PushOptions(delaySeconds: 30, maxAttempts: 6));
        self::assertNull($this->driver->reserve());
        $this->clock->advance(30);

        $job = $this->driver->reserve();
        self::assertNotNull($job);
        $this->driver->release($job, 10);
        self::assertNull($this->driver->reserve());
        $this->clock->advance(10);

        $job = $this->driver->reserve();
        self::assertNotNull($job);
        self::assertSame(2, $job->attempts);

        $this->clock->advance(90);
        self::assertTrue($this->driver->touch($job));
        $this->clock->advance(90);
        self::assertNull($this->driver->reserve(), 'touched job must stay reserved');

        $this->clock->advance(11);
        $fresh = $this->driver->reserve();
        self::assertNotNull($fresh);
        self::assertSame(3, $fresh->attempts);
        self::assertFalse($this->driver->touch($job));
        $this->driver->ack($job);
        self::assertSame(1, $this->countRows('queue_jobs'), 'stale ack must be ignored');

        $this->driver->fail($fresh, new RuntimeException('mysql-fail'));
        self::assertSame(0, $this->countRows('queue_jobs'));
        $failed = $this->driver->listFailed();
        self::assertCount(1, $failed);
        self::assertSame(6, $failed[0]['max_attempts']);
        self::assertSame(['k' => 'v'], $failed[0]['payload']);
        self::assertStringContainsString('mysql-fail', (string) $failed[0]['exception']);

        self::assertNotNull($this->driver->retryFailed($failed[0]['id']));
        $again = $this->driver->reserve();
        self::assertNotNull($again);
        self::assertSame(6, $again->maxAttempts);
        self::assertSame(0, $this->countRows('queue_failed_jobs'));
    }
}
