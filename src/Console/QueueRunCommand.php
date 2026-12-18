<?php

declare(strict_types=1);

namespace Irice\QueueLite\Console;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Irice\QueueLite\Worker\Worker;
use Irice\QueueLite\Worker\WorkerOptions;

#[AsCommand(name: 'queue:run', description: 'Process available jobs and exit when the queue is empty (cron friendly).')]
final class QueueRunCommand extends Command
{
    public function __construct(
        private readonly Worker $worker,
        private readonly string $defaultQueue = 'default',
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('queue', null, InputOption::VALUE_REQUIRED, 'Queue name', $this->defaultQueue)
            ->addOption('max-jobs', null, InputOption::VALUE_REQUIRED, 'Stop after processing this many jobs')
            ->addOption('max-time', null, InputOption::VALUE_REQUIRED, 'Stop after running this many seconds')
            ->addOption('memory', null, InputOption::VALUE_REQUIRED, 'Stop when memory usage exceeds this many MB')
            ->addOption('wait', null, InputOption::VALUE_REQUIRED, 'Long-poll wait seconds passed to the driver', '0');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $queue = (string) $input->getOption('queue');
        $options = new WorkerOptions(
            sleepSeconds: 0,
            maxJobs: self::nullableInt($input->getOption('max-jobs')),
            maxTimeSeconds: self::nullableInt($input->getOption('max-time')),
            memoryLimitMb: self::nullableInt($input->getOption('memory')),
            waitSeconds: max(0, (int) $input->getOption('wait')),
            stopWhenEmpty: true,
        );

        $processed = $this->worker->run($queue, $options);
        $output->writeln(sprintf('Processed %d job(s) from queue "%s".', $processed, $queue));

        return Command::SUCCESS;
    }

    private static function nullableInt(mixed $value): ?int
    {
        return $value === null || $value === '' ? null : max(0, (int) $value);
    }
}
