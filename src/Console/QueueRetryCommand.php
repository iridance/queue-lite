<?php

declare(strict_types=1);

namespace Irice\QueueLite\Console;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Irice\QueueLite\Contract\DriverInterface;
use Irice\QueueLite\Contract\FailedJobStorageInterface;

#[AsCommand(name: 'queue:retry', description: 'Push failed jobs back onto the queue (DB driver).')]
final class QueueRetryCommand extends Command
{
    public function __construct(
        private readonly DriverInterface $driver,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('id', InputArgument::OPTIONAL, 'Failed job ID')
            ->addOption('all', null, InputOption::VALUE_NONE, 'Retry all failed jobs')
            ->addOption('queue', null, InputOption::VALUE_REQUIRED, 'With --all: only failed jobs of this queue');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->driver instanceof FailedJobStorageInterface) {
            $output->writeln('<error>The configured queue driver does not store failed jobs. queue:retry requires the "db" driver.</error>');

            return Command::FAILURE;
        }

        if ((bool) $input->getOption('all')) {
            $queue = $input->getOption('queue');
            $count = $this->driver->retryAllFailed(is_string($queue) && $queue !== '' ? $queue : null);
            $output->writeln(sprintf('Retried %d failed job(s).', $count));

            return Command::SUCCESS;
        }

        $id = $input->getArgument('id');
        if (!is_string($id) || $id === '') {
            $output->writeln('<error>Provide a failed job ID or use --all.</error>');

            return Command::INVALID;
        }

        $newId = $this->driver->retryFailed($id);
        if ($newId === null) {
            $output->writeln(sprintf('<error>Failed job "%s" not found.</error>', $id));

            return Command::FAILURE;
        }

        $output->writeln(sprintf('Failed job "%s" pushed back to the queue as job "%s".', $id, $newId));

        return Command::SUCCESS;
    }
}
