<?php

declare(strict_types=1);

use Aws\Sqs\SqsClient;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Yiisoft\Db\Connection\ConnectionInterface;
use Irice\QueueLite\Contract\DriverInterface;
use Irice\QueueLite\Contract\HandlerResolverInterface;
use Irice\QueueLite\Contract\QueueInterface;
use Irice\QueueLite\Contract\RetryStrategyInterface;
use Irice\QueueLite\Driver\DbDriver;
use Irice\QueueLite\Driver\InMemoryDriver;
use Irice\QueueLite\Driver\SqsDriver;
use Irice\QueueLite\Driver\SyncDriver;
use Irice\QueueLite\Handler\ContainerHandlerResolver;
use Irice\QueueLite\Queue;
use Irice\QueueLite\Retry\ExponentialBackoffStrategy;
use Irice\QueueLite\Worker\Worker;

/**
 * DI definitions (yiisoft/config "common" group). $params is provided by yiisoft/config.
 *
 * @var array<string, mixed> $params
 */
$p = $params['irice/queue-lite'] ?? [];

return [
    DriverInterface::class => static function (ContainerInterface $container) use ($p): DriverInterface {
        $driver = (string) ($p['driver'] ?? 'db');
        $defaultQueue = (string) ($p['defaultQueue'] ?? 'default');
        $defaultMaxAttempts = (int) ($p['defaultMaxAttempts'] ?? 3);

        return match ($driver) {
            'db' => new DbDriver(
                $container->get(ConnectionInterface::class),
                (string) ($p['db']['jobsTable'] ?? 'queue_jobs'),
                (string) ($p['db']['failedTable'] ?? 'queue_failed_jobs'),
                (int) ($p['db']['visibilityTimeout'] ?? 300),
                $defaultMaxAttempts,
                $defaultQueue,
                logger: $container->has(LoggerInterface::class) ? $container->get(LoggerInterface::class) : null,
            ),
            'sqs' => new SqsDriver(
                $container->has(SqsClient::class)
                    ? $container->get(SqsClient::class)
                    : new SqsClient(array_filter([
                        'region' => (string) ($p['sqs']['region'] ?? 'ap-northeast-1'),
                        'version' => (string) ($p['sqs']['version'] ?? 'latest'),
                        'endpoint' => $p['sqs']['endpoint'] ?? null,
                    ], static fn (mixed $v): bool => $v !== null)),
                (array) ($p['sqs']['queueUrlMap'] ?? []),
                isset($p['sqs']['defaultQueueUrl']) ? (string) $p['sqs']['defaultQueueUrl'] : null,
                isset($p['sqs']['queueUrlPrefix']) ? (string) $p['sqs']['queueUrlPrefix'] : null,
                (int) ($p['sqs']['visibilityTimeout'] ?? 60),
                $defaultMaxAttempts,
                $defaultQueue,
                (bool) ($p['sqs']['deleteOnFail'] ?? false),
                logger: $container->has(LoggerInterface::class) ? $container->get(LoggerInterface::class) : null,
            ),
            'sync' => new SyncDriver(
                $container->get(HandlerResolverInterface::class),
                $defaultMaxAttempts,
                $defaultQueue,
            ),
            'memory' => new InMemoryDriver(
                $defaultMaxAttempts,
                $defaultQueue,
            ),
            default => throw new InvalidArgumentException(sprintf(
                'Unknown queue-lite driver "%s". Use db, sqs, sync or memory.',
                $driver,
            )),
        };
    },

    QueueInterface::class => Queue::class,
    Queue::class => static fn (ContainerInterface $container): Queue => new Queue(
        $container->get(DriverInterface::class),
    ),

    HandlerResolverInterface::class => static fn (ContainerInterface $container): ContainerHandlerResolver => new ContainerHandlerResolver(
        $container,
        (array) ($p['handlers'] ?? []),
    ),

    RetryStrategyInterface::class => static fn (): ExponentialBackoffStrategy => new ExponentialBackoffStrategy(
        (int) ($p['retry']['baseDelay'] ?? 5),
        (float) ($p['retry']['multiplier'] ?? 2.0),
        (int) ($p['retry']['maxDelay'] ?? 3600),
        (float) ($p['retry']['jitter'] ?? 0.0),
    ),

    Worker::class => static fn (ContainerInterface $container): Worker => new Worker(
        $container->get(DriverInterface::class),
        $container->get(HandlerResolverInterface::class),
        $container->get(RetryStrategyInterface::class),
        $container->has(LoggerInterface::class) ? $container->get(LoggerInterface::class) : new NullLogger(),
    ),
];
