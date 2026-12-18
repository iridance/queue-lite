<?php

declare(strict_types=1);

namespace Irice\QueueLite\Tests;

use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Irice\QueueLite\Driver\InMemoryDriver;
use Irice\QueueLite\Driver\SyncDriver;
use Irice\QueueLite\Handler\ContainerHandlerResolver;
use Irice\QueueLite\Message\PushOptions;
use Irice\QueueLite\Queue;
use Irice\QueueLite\Tests\Support\RecordingHandler;

final class InMemoryAndSyncDriverTest extends TestCase
{
    public function testInMemoryPushReserveAck(): void
    {
        $driver = new InMemoryDriver();
        $queue = new Queue($driver);

        $id = $queue->push('send-email', ['to' => 'a@b.c'], new PushOptions(queue: 'mail'));
        self::assertNotSame('', $id);
        self::assertCount(1, $driver->pushed());
        self::assertNull($driver->reserve('default'));

        $job = $driver->reserve('mail');
        self::assertNotNull($job);
        self::assertSame('send-email', $job->jobName);
        self::assertSame(['to' => 'a@b.c'], $job->payload);
        self::assertSame(1, $job->attempts);

        $driver->ack($job);
        self::assertCount(1, $driver->acked());
        self::assertNull($driver->reserve('mail'));
    }

    public function testInMemoryDelayAndRelease(): void
    {
        $driver = new InMemoryDriver();
        $driver->push('later-job', [], new PushOptions(delaySeconds: 60));
        self::assertNull($driver->reserve());

        $driver->push('job', []);
        $job = $driver->reserve();
        self::assertNotNull($job);
        $driver->release($job, 30);
        self::assertNull($driver->reserve());
        self::assertCount(1, $driver->released());
    }

    public function testInMemoryFail(): void
    {
        $driver = new InMemoryDriver();
        $driver->push('job', []);
        $job = $driver->reserve();
        self::assertNotNull($job);
        $driver->fail($job, new \RuntimeException('x'));
        self::assertCount(1, $driver->failed());
        self::assertNull($driver->reserve());
    }

    public function testSyncDriverRunsHandlerImmediately(): void
    {
        $handler = new RecordingHandler();
        $container = new class($handler) implements ContainerInterface {
            public function __construct(private readonly object $handler)
            {
            }

            public function get(string $id): mixed
            {
                return $this->handler;
            }

            public function has(string $id): bool
            {
                return true;
            }
        };

        $driver = new SyncDriver(new ContainerHandlerResolver($container, ['greet' => RecordingHandler::class]));
        $queue = new Queue($driver);
        $queue->push('greet', ['name' => 'Irice']);

        self::assertCount(1, $handler->handled);
        self::assertSame(['name' => 'Irice'], $handler->handled[0]->payload);
        self::assertNull($driver->reserve());
    }
}
