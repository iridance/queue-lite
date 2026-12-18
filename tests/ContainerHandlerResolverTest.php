<?php

declare(strict_types=1);

namespace Irice\QueueLite\Tests;

use PHPUnit\Framework\TestCase;
use Yiisoft\Di\Container;
use Yiisoft\Di\ContainerConfig;
use Irice\QueueLite\Exception\HandlerNotFoundException;
use Irice\QueueLite\Exception\QueueException;
use Irice\QueueLite\Handler\ContainerHandlerResolver;
use Irice\QueueLite\Queue;
use Irice\QueueLite\Driver\InMemoryDriver;
use Irice\QueueLite\Tests\Support\FailingHandler;
use Irice\QueueLite\Tests\Support\RecordingHandler;
use Irice\QueueLite\Tests\Support\SelfHandledJob;
use Irice\QueueLite\Worker\Worker;

final class ContainerHandlerResolverTest extends TestCase
{
    private function container(): Container
    {
        return new Container(ContainerConfig::create());
    }

    public function testResolvesMappedHandler(): void
    {
        $resolver = new ContainerHandlerResolver($this->container(), ['email' => RecordingHandler::class]);
        self::assertInstanceOf(RecordingHandler::class, $resolver->resolve('email'));
    }

    public function testResolvesDirectFqcnHandler(): void
    {
        $resolver = new ContainerHandlerResolver($this->container());
        self::assertInstanceOf(SelfHandledJob::class, $resolver->resolve(SelfHandledJob::class));
    }

    public function testMissingHandlerThrows(): void
    {
        $resolver = new ContainerHandlerResolver($this->container());
        $this->expectException(HandlerNotFoundException::class);
        $resolver->resolve('does-not-exist');
    }

    public function testMappedHandlerMustImplementInterface(): void
    {
        $resolver = new ContainerHandlerResolver($this->container(), ['bad' => \stdClass::class]);
        $this->expectException(QueueException::class);
        $resolver->resolve('bad');
    }

    public function testPushJobUsesJobQueueAndClassName(): void
    {
        SelfHandledJob::$handled = [];
        $driver = new InMemoryDriver();
        $queue = new Queue($driver);
        $queue->pushJob(new SelfHandledJob('A-1'));

        self::assertCount(1, $driver->pushed());
        self::assertSame('orders', $driver->pushed()[0]->queue);
        self::assertSame(SelfHandledJob::class, $driver->pushed()[0]->jobName);

        $worker = new Worker($driver, new ContainerHandlerResolver($this->container()));
        self::assertTrue($worker->processNext('orders'));
        self::assertSame([['order_id' => 'A-1']], SelfHandledJob::$handled);
        self::assertCount(1, $driver->acked());
    }

    public function testLaterSetsDelay(): void
    {
        $driver = new InMemoryDriver();
        (new Queue($driver))->later(120, 'email', []);
        self::assertNull($driver->reserve());
    }
}
