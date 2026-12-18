<?php

declare(strict_types=1);

namespace Irice\QueueLite\Tests;

use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Application;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Di\Container;
use Yiisoft\Di\ContainerConfig;
use Irice\QueueLite\Console\QueueFailedCommand;
use Irice\QueueLite\Console\QueueRetryCommand;
use Irice\QueueLite\Console\QueueRunCommand;
use Irice\QueueLite\Console\QueueWorkCommand;
use Irice\QueueLite\Contract\DriverInterface;
use Irice\QueueLite\Contract\HandlerResolverInterface;
use Irice\QueueLite\Contract\QueueInterface;
use Irice\QueueLite\Contract\RetryStrategyInterface;
use Irice\QueueLite\Driver\DbDriver;
use Irice\QueueLite\Driver\InMemoryDriver;
use Irice\QueueLite\Driver\SyncDriver;
use Irice\QueueLite\Queue;
use Irice\QueueLite\Tests\Support\TestConnections;
use Irice\QueueLite\Worker\Worker;

final class ConfigDefinitionsTest extends TestCase
{
    /**
     * @param array<string, mixed> $overrides
     */
    private function container(array $overrides = []): Container
    {
        $params = require dirname(__DIR__) . '/config/params.php';
        $params['irice/queue-lite'] = array_replace($params['irice/queue-lite'], $overrides);
        $definitions = require dirname(__DIR__) . '/config/common.php';
        $definitions += require dirname(__DIR__) . '/config/console.php';
        $definitions[ConnectionInterface::class] = TestConnections::sqliteMemory();
        $definitions[\Psr\Log\LoggerInterface::class] = NullLogger::class;

        return new Container(ContainerConfig::create()->withDefinitions($definitions));
    }

    public function testParamsDefaults(): void
    {
        $params = require dirname(__DIR__) . '/config/params.php';
        self::assertArrayHasKey('irice/queue-lite', $params);
        self::assertContains($params['irice/queue-lite']['driver'], ['db', 'sqs', 'sync', 'memory']);
    }

    public function testDbDriverWiring(): void
    {
        $c = $this->container(['driver' => 'db']);
        self::assertInstanceOf(DbDriver::class, $c->get(DriverInterface::class));
        self::assertInstanceOf(Queue::class, $c->get(QueueInterface::class));
        self::assertInstanceOf(HandlerResolverInterface::class, $c->get(HandlerResolverInterface::class));
        self::assertInstanceOf(RetryStrategyInterface::class, $c->get(RetryStrategyInterface::class));
        self::assertInstanceOf(Worker::class, $c->get(Worker::class));
    }

    public function testMemoryAndSyncDriverWiring(): void
    {
        self::assertInstanceOf(InMemoryDriver::class, $this->container(['driver' => 'memory'])->get(DriverInterface::class));
        self::assertInstanceOf(SyncDriver::class, $this->container(['driver' => 'sync'])->get(DriverInterface::class));
    }

    public function testUnknownDriverThrows(): void
    {
        // yiisoft/di >= 1.3 wraps the error in BuildingException; older versions rethrow it as is.
        try {
            $this->container(['driver' => 'nope'])->get(DriverInterface::class);
            self::fail('Expected an exception for an unknown driver.');
        } catch (\Throwable $e) {
            $messages = [];
            for ($current = $e; $current !== null; $current = $current->getPrevious()) {
                $messages[] = $current->getMessage();
            }
            self::assertStringContainsString('Unknown queue-lite driver "nope"', implode("\n", $messages));
        }
    }

    public function testConsoleCommandsResolve(): void
    {
        $c = $this->container(['driver' => 'memory']);
        $app = new Application();
        foreach ([QueueWorkCommand::class, QueueRunCommand::class, QueueFailedCommand::class, QueueRetryCommand::class] as $class) {
            $command = $c->get($class);
            // symfony/console 7.4+ has addCommand(); add() is the API of older versions.
            method_exists($app, 'addCommand') ? $app->addCommand($command) : $app->add($command);
        }
        self::assertTrue($app->has('queue:work'));
        self::assertTrue($app->has('queue:run'));
        self::assertTrue($app->has('queue:failed'));
        self::assertTrue($app->has('queue:retry'));
    }
}
