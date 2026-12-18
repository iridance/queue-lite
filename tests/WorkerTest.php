<?php

declare(strict_types=1);

namespace Irice\QueueLite\Tests;

use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Yiisoft\Db\Connection\ConnectionInterface;
use Irice\QueueLite\Tests\Support\TestConnections;
use Irice\QueueLite\Driver\DbDriver;
use Irice\QueueLite\Handler\ContainerHandlerResolver;
use Irice\QueueLite\Message\PushOptions;
use Irice\QueueLite\Tests\Support\FailingHandler;
use Irice\QueueLite\Tests\Support\FakeClock;
use Irice\QueueLite\Tests\Support\RecordingHandler;
use Irice\QueueLite\Worker\Worker;
use Irice\QueueLite\Worker\WorkerOptions;

final class WorkerTest extends TestCase
{
    private ConnectionInterface $db;
    private FakeClock $clock;
    private DbDriver $driver;
    private RecordingHandler $ok;
    private FailingHandler $bad;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('pdo_sqlite not available');
        }
        $this->db = TestConnections::sqliteMemory();
        $this->db->createCommand('CREATE TABLE queue_jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, queue VARCHAR(128) NOT NULL DEFAULT \'default\', job_name VARCHAR(255) NOT NULL, payload TEXT NOT NULL, attempts INTEGER NOT NULL DEFAULT 0, max_attempts INTEGER NOT NULL DEFAULT 3, available_at BIGINT NOT NULL, reserved_at BIGINT NULL, created_at BIGINT NOT NULL)')->execute();
        $this->db->createCommand('CREATE TABLE queue_failed_jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, queue VARCHAR(128) NOT NULL DEFAULT \'default\', job_name VARCHAR(255) NOT NULL, payload TEXT NOT NULL, attempts INTEGER NOT NULL DEFAULT 0, max_attempts INTEGER NOT NULL DEFAULT 3, exception TEXT NULL, failed_at BIGINT NOT NULL)')->execute();
        $this->clock = new FakeClock();
        $this->driver = new DbDriver($this->db, clock: $this->clock);
        $this->ok = new RecordingHandler();
        $this->bad = new FailingHandler();
    }

    private function worker(): Worker
    {
        $ok = $this->ok;
        $bad = $this->bad;
        $container = new class($ok, $bad) implements ContainerInterface {
            public function __construct(private readonly object $ok, private readonly object $bad)
            {
            }

            public function get(string $id): mixed
            {
                return $id === FailingHandler::class ? $this->bad : $this->ok;
            }

            public function has(string $id): bool
            {
                return true;
            }
        };

        return new Worker(
            $this->driver,
            new ContainerHandlerResolver($container, ['ok' => RecordingHandler::class, 'bad' => FailingHandler::class]),
            clock: $this->clock,
        );
    }

    private function countRows(string $table): int
    {
        return (int) $this->db->createCommand("SELECT COUNT(*) FROM {$table}")->queryScalar();
    }

    public function testAcksOnSuccess(): void
    {
        $this->driver->push('ok', ['n' => 1]);
        self::assertTrue($this->worker()->processNext('default'));
        self::assertCount(1, $this->ok->handled);
        self::assertSame(0, $this->countRows('queue_jobs'));
        self::assertFalse($this->worker()->processNext('default'));
    }

    public function testReleasesWithBackoffWhenAttemptsRemain(): void
    {
        $this->driver->push('bad', [], new PushOptions(maxAttempts: 3));
        self::assertTrue($this->worker()->processNext('default'));

        self::assertSame(1, $this->countRows('queue_jobs'));
        self::assertSame(0, $this->countRows('queue_failed_jobs'));
        $row = $this->db->createCommand('SELECT reserved_at, available_at, attempts FROM queue_jobs')->queryOne();
        self::assertNull($row['reserved_at']);
        self::assertSame(1, (int) $row['attempts']);
        // default exponential backoff base delay is 5s
        self::assertSame(5, (int) $row['available_at'] - $this->clock->now());
    }

    public function testFailsWhenMaxAttemptsReached(): void
    {
        $this->driver->push('bad', [], new PushOptions(maxAttempts: 2));
        $worker = $this->worker();

        $worker->processNext('default');
        $this->clock->advance(3600);
        $worker->processNext('default');

        self::assertSame(2, $this->bad->calls);
        self::assertSame(0, $this->countRows('queue_jobs'));
        self::assertSame(1, $this->countRows('queue_failed_jobs'));
    }

    public function testUnknownJobFailsImmediatelyWithoutRetry(): void
    {
        $this->driver->push('no-such-job', [], new PushOptions(maxAttempts: 5));

        self::assertTrue($this->worker()->processNext('default'));

        self::assertSame(0, $this->countRows('queue_jobs'));
        $failed = $this->driver->listFailed();
        self::assertCount(1, $failed);
        self::assertSame(1, $failed[0]['attempts']);
        self::assertStringContainsString('HandlerNotFoundException', (string) $failed[0]['exception']);
    }

    public function testRunStopsWhenEmptyAndRespectsMaxJobs(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->driver->push('ok', ['i' => $i]);
        }
        $worker = $this->worker();

        self::assertSame(3, $worker->run('default', new WorkerOptions(stopWhenEmpty: true)));
        self::assertCount(3, $this->ok->handled);

        for ($i = 0; $i < 3; $i++) {
            $this->driver->push('ok', ['i' => $i]);
        }
        self::assertSame(2, $worker->run('default', new WorkerOptions(maxJobs: 2)));
        self::assertSame(1, $this->countRows('queue_jobs'));
    }
}
