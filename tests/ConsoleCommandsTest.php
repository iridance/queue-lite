<?php

declare(strict_types=1);

namespace Irice\QueueLite\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Yiisoft\Di\Container;
use Yiisoft\Di\ContainerConfig;
use Irice\QueueLite\Tests\Support\TestConnections;
use Irice\QueueLite\Console\QueueFailedCommand;
use Irice\QueueLite\Console\QueueRetryCommand;
use Irice\QueueLite\Console\QueueRunCommand;
use Irice\QueueLite\Console\QueueWorkCommand;
use Irice\QueueLite\Driver\DbDriver;
use Irice\QueueLite\Handler\ContainerHandlerResolver;
use Irice\QueueLite\Tests\Support\RecordingHandler;
use Irice\QueueLite\Worker\Worker;

final class ConsoleCommandsTest extends TestCase
{
    private DbDriver $driver;
    private RecordingHandler $handler;
    private Application $app;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('pdo_sqlite not available');
        }
        $db = TestConnections::sqliteMemory();
        $db->createCommand("CREATE TABLE queue_jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, queue VARCHAR(128) NOT NULL DEFAULT 'default', job_name VARCHAR(255) NOT NULL, payload TEXT NOT NULL, attempts INTEGER NOT NULL DEFAULT 0, max_attempts INTEGER NOT NULL DEFAULT 3, available_at BIGINT NOT NULL, reserved_at BIGINT NULL, created_at BIGINT NOT NULL)")->execute();
        $db->createCommand("CREATE TABLE queue_failed_jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, queue VARCHAR(128) NOT NULL DEFAULT 'default', job_name VARCHAR(255) NOT NULL, payload TEXT NOT NULL, attempts INTEGER NOT NULL DEFAULT 0, max_attempts INTEGER NOT NULL DEFAULT 3, exception TEXT NULL, failed_at BIGINT NOT NULL)")->execute();

        $this->driver = new DbDriver($db);
        $this->handler = new RecordingHandler();
        $handler = $this->handler;
        $worker = new Worker($this->driver, new ContainerHandlerResolver(new Container(ContainerConfig::create()), ['ok' => RecordingHandler::class]));
        // map RecordingHandler via container: use a resolver with instance map instead
        $worker = new Worker($this->driver, new ContainerHandlerResolver(new Container(ContainerConfig::create()), ['ok' => $handler]));

        $this->app = new Application();
        $this->app->setAutoExit(false);
        $this->app->addCommands([
            new QueueWorkCommand($worker),
            new QueueRunCommand($worker),
            new QueueFailedCommand($this->driver),
            new QueueRetryCommand($this->driver),
        ]);
    }

    public function testQueueRunDrainsQueue(): void
    {
        $this->driver->push('ok', ['a' => 1]);
        $this->driver->push('ok', ['a' => 2]);

        $tester = new CommandTester($this->app->find('queue:run'));
        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('Processed 2 job(s)', $tester->getDisplay());
        self::assertCount(2, $this->handler->handled);
        self::assertSame(0, $this->driver->countPending());
    }

    public function testQueueWorkStopsAtMaxJobs(): void
    {
        $this->driver->push('ok', []);
        $this->driver->push('ok', []);

        $tester = new CommandTester($this->app->find('queue:work'));
        self::assertSame(0, $tester->execute(['--max-jobs' => '1']));
        self::assertCount(1, $this->handler->handled);
        self::assertSame(1, $this->driver->countPending());
    }

    public function testFailedAndRetryCommands(): void
    {
        $this->driver->push('ok', ['a' => 1]);
        $job = $this->driver->reserve();
        self::assertNotNull($job);
        $this->driver->fail($job, new \RuntimeException('nope'));

        $failed = new CommandTester($this->app->find('queue:failed'));
        self::assertSame(0, $failed->execute([]));
        self::assertStringContainsString('nope', $failed->getDisplay());

        $id = (string) $this->driver->listFailed()[0]['id'];
        $retry = new CommandTester($this->app->find('queue:retry'));
        self::assertSame(0, $retry->execute(['id' => $id]));
        self::assertSame(1, $this->driver->countPending());
        self::assertSame([], $this->driver->listFailed());

        self::assertSame(1, $retry->execute(['id' => '999']));

        $job = $this->driver->reserve();
        self::assertNotNull($job);
        $this->driver->fail($job, new \RuntimeException('again'));
        self::assertSame(0, $retry->execute(['--all' => true]));
        self::assertStringContainsString('Retried 1 failed job(s).', $retry->getDisplay());
        self::assertSame(1, $this->driver->countPending());
    }
}
