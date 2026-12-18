<?php

declare(strict_types=1);

use Psr\Container\ContainerInterface;
use Irice\QueueLite\Console\QueueFailedCommand;
use Irice\QueueLite\Console\QueueRetryCommand;
use Irice\QueueLite\Console\QueueRunCommand;
use Irice\QueueLite\Console\QueueWorkCommand;
use Irice\QueueLite\Contract\DriverInterface;
use Irice\QueueLite\Worker\Worker;

/**
 * Console DI definitions. If your console app uses yiisoft/yii-console, map command names
 * to these classes in its 'commands' parameter. Otherwise register the command objects
 * manually (see README).
 *
 * @var array<string, mixed> $params
 */
$p = $params['irice/queue-lite'] ?? [];
$defaultQueue = (string) ($p['defaultQueue'] ?? 'default');

return [
    QueueWorkCommand::class => static fn (ContainerInterface $c): QueueWorkCommand => new QueueWorkCommand(
        $c->get(Worker::class),
        $defaultQueue,
    ),
    QueueRunCommand::class => static fn (ContainerInterface $c): QueueRunCommand => new QueueRunCommand(
        $c->get(Worker::class),
        $defaultQueue,
    ),
    QueueFailedCommand::class => static fn (ContainerInterface $c): QueueFailedCommand => new QueueFailedCommand(
        $c->get(DriverInterface::class),
    ),
    QueueRetryCommand::class => static fn (ContainerInterface $c): QueueRetryCommand => new QueueRetryCommand(
        $c->get(DriverInterface::class),
    ),
];
