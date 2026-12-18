<?php

declare(strict_types=1);

namespace Irice\QueueLite\Console;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Irice\QueueLite\Contract\DriverInterface;
use Irice\QueueLite\Contract\FailedJobStorageInterface;

#[AsCommand(name: 'queue:failed', description: 'List failed jobs (DB driver).')]
final class QueueFailedCommand extends Command
{
    public function __construct(
        private readonly DriverInterface $driver,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('queue', null, InputOption::VALUE_REQUIRED, 'Only show failed jobs of this queue')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum rows', '100');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->driver instanceof FailedJobStorageInterface) {
            $output->writeln('<error>The configured queue driver does not store failed jobs. queue:failed requires the "db" driver.</error>');

            return Command::FAILURE;
        }

        $queue = $input->getOption('queue');
        $rows = $this->driver->listFailed(
            is_string($queue) && $queue !== '' ? $queue : null,
            max(1, (int) $input->getOption('limit')),
        );

        if ($rows === []) {
            $output->writeln('No failed jobs.');

            return Command::SUCCESS;
        }

        $table = new Table($output);
        $table->setHeaders(['ID', 'Queue', 'Job', 'Attempts', 'Failed at', 'Exception']);
        foreach ($rows as $row) {
            $exception = (string) ($row['exception'] ?? '');
            $firstLine = strtok($exception, "\n");
            $table->addRow([
                (string) $row['id'],
                (string) $row['queue'],
                (string) $row['job_name'],
                (string) $row['attempts'],
                date('Y-m-d H:i:s', (int) $row['failed_at']),
                mb_strimwidth($firstLine === false ? '' : $firstLine, 0, 80, '...'),
            ]);
        }
        $table->render();

        return Command::SUCCESS;
    }
}
