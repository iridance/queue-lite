<?php

declare(strict_types=1);

namespace Irice\QueueLite\Tests;

use PDO;
use PHPUnit\Framework\TestCase;
use Yiisoft\Db\Migration\Informer\NullMigrationInformer;
use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Connection\ConnectionInterface;
use Irice\QueueLite\Tests\Support\TestConnections;
use Irice\QueueLite\Driver\DbDriver;
use Irice\QueueLite\Message\PushOptions;
use Irice\QueueLite\Migration\M261219000000CreateQueueTables;
use Irice\QueueLite\Tests\Support\FakeClock;

/**
 * Real PostgreSQL integration tests. Skipped unless QUEUE_LITE_PGSQL_DSN is set, e.g.
 * QUEUE_LITE_PGSQL_DSN='pgsql:host=127.0.0.1;dbname=queuetest' QUEUE_LITE_PGSQL_USER=queuetest QUEUE_LITE_PGSQL_PASSWORD=...
 */
final class DbDriverPgsqlTest extends TestCase
{
    private ConnectionInterface $db;
    private FakeClock $clock;
    private DbDriver $driver;

    protected function setUp(): void
    {
        $dsn = getenv('QUEUE_LITE_PGSQL_DSN');
        if ($dsn === false || $dsn === '' || !extension_loaded('pdo_pgsql')) {
            self::markTestSkipped('QUEUE_LITE_PGSQL_DSN not set');
        }

        $this->db = TestConnections::pgsql(
            $dsn,
            (string) (getenv('QUEUE_LITE_PGSQL_USER') ?: ''),
            (string) (getenv('QUEUE_LITE_PGSQL_PASSWORD') ?: ''),
        );
        $this->db->createCommand('DROP TABLE IF EXISTS queue_jobs, queue_failed_jobs')->execute();

        $migration = new M261219000000CreateQueueTables();
        $migration->up(new MigrationBuilder($this->db, new NullMigrationInformer()));

        $this->clock = new FakeClock();
        $this->driver = new DbDriver($this->db, visibilityTimeout: 100, clock: $this->clock);
    }

    private function countRows(string $table): int
    {
        return (int) $this->db->createCommand("SELECT COUNT(*) FROM {$table}")->queryScalar();
    }

    public function testMigrationCreatesJsonbTables(): void
    {
        $type = $this->db->createCommand(
            "SELECT data_type FROM information_schema.columns WHERE table_name = 'queue_jobs' AND column_name = 'payload'",
        )->queryScalar();
        self::assertSame('jsonb', $type);

        $index = $this->db->createCommand(
            "SELECT indexdef FROM pg_indexes WHERE indexname = 'idx_queue_jobs_reserve'",
        )->queryScalar();
        self::assertIsString($index);
        self::assertStringContainsString('(queue, available_at, reserved_at)', $index);

        // idempotent
        (new M261219000000CreateQueueTables())->up(new MigrationBuilder($this->db, new NullMigrationInformer()));
    }

    public function testPushReserveAckWithSkipLocked(): void
    {
        self::assertSame('pgsql', $this->db->getDriverName());
        $id = $this->driver->push('order-webhook', ['訂單' => 'A1'], new PushOptions(queue: 'webhooks', maxAttempts: 4));
        self::assertNotSame('', $id);
        self::assertSame(
            'object',
            $this->db->createCommand('SELECT jsonb_typeof(payload) FROM queue_jobs')->queryScalar(),
            'payload must be stored as a JSONB object, not a double-encoded JSON string',
        );
        self::assertNull($this->driver->reserve('default'));

        $job = $this->driver->reserve('webhooks');
        self::assertNotNull($job);
        self::assertSame($id, $job->id);
        self::assertSame(['訂單' => 'A1'], $job->payload);
        self::assertSame(1, $job->attempts);
        self::assertSame(4, $job->maxAttempts);
        self::assertNull($this->driver->reserve('webhooks'));

        $this->driver->ack($job);
        self::assertSame(0, $this->countRows('queue_jobs'));
    }

    public function testConcurrentWorkersSkipLockedRows(): void
    {
        $this->driver->push('a', []);
        $this->driver->push('b', []);

        // Simulate another worker holding a row lock inside an open transaction.
        $other = new PDO(
            (string) getenv('QUEUE_LITE_PGSQL_DSN'),
            (string) (getenv('QUEUE_LITE_PGSQL_USER') ?: ''),
            (string) (getenv('QUEUE_LITE_PGSQL_PASSWORD') ?: ''),
        );
        $other->beginTransaction();
        $locked = $other->query('SELECT id FROM queue_jobs ORDER BY id ASC LIMIT 1 FOR UPDATE')->fetchColumn();

        $job = $this->driver->reserve();
        self::assertNotNull($job);
        self::assertNotSame((string) $locked, $job->id);
        self::assertSame('b', $job->jobName);

        // Only the locked row is left and it is skipped, so nothing is reservable.
        self::assertNull($this->driver->reserve());

        $other->rollBack();
        $after = $this->driver->reserve();
        self::assertNotNull($after);
        self::assertSame((string) $locked, $after->id);
    }

    public function testDelayReleaseStaleAndFail(): void
    {
        $this->driver->push('job', [], new PushOptions(delaySeconds: 30));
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

        // worker died: stale after visibility timeout
        $this->clock->advance(101);
        $stale = $this->driver->reserve();
        self::assertNotNull($stale);
        self::assertSame(3, $stale->attempts);

        $this->driver->fail($stale, new \RuntimeException('pg-fail'));
        self::assertSame(0, $this->countRows('queue_jobs'));
        $failed = $this->driver->listFailed();
        self::assertCount(1, $failed);
        self::assertStringContainsString('pg-fail', (string) $failed[0]['exception']);

        self::assertNotNull($this->driver->retryFailed((string) $failed[0]['id']));
        self::assertSame(1, $this->countRows('queue_jobs'));
        self::assertSame(0, $this->countRows('queue_failed_jobs'));
    }

    public function testTouchOwnershipAndFailedMaxAttempts(): void
    {
        $this->driver->push('long', ['k' => 'v'], new PushOptions(maxAttempts: 6));
        $job = $this->driver->reserve();
        self::assertNotNull($job);

        $this->clock->advance(90);
        self::assertTrue($this->driver->touch($job));
        $this->clock->advance(90);
        self::assertNull($this->driver->reserve(), 'touched job must stay reserved');

        $this->clock->advance(11);
        $fresh = $this->driver->reserve();
        self::assertNotNull($fresh);
        self::assertFalse($this->driver->touch($job));
        $this->driver->ack($job);
        self::assertSame(1, $this->countRows('queue_jobs'), 'stale ack must be ignored');

        $this->driver->fail($fresh, new \RuntimeException('boom'));
        $failed = $this->driver->listFailed();
        self::assertSame(6, $failed[0]['max_attempts']);
        self::assertSame(['k' => 'v'], $failed[0]['payload']);

        self::assertNotNull($this->driver->retryFailed($failed[0]['id']));
        $again = $this->driver->reserve();
        self::assertNotNull($again);
        self::assertSame(6, $again->maxAttempts);
    }

    public function testMigrationDown(): void
    {
        (new M261219000000CreateQueueTables())->down(new MigrationBuilder($this->db, new NullMigrationInformer()));
        $exists = $this->db->createCommand("SELECT to_regclass('queue_jobs')")->queryScalar();
        self::assertNull($exists);
    }
}
