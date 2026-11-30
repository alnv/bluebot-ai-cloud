<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\Maintenance\JobRunner;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:jobs:run', description: 'Runs a periodic job now (alternative to the scheduler, e.g. for cron).')]
final class RunJobCommand extends Command
{
    public function __construct(private readonly JobRunner $jobs)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('job', InputArgument::REQUIRED, implode(' | ', JobRunner::JOBS).' | all');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $job = (string) $input->getArgument('job');
        foreach ('all' === $job ? JobRunner::JOBS : [$job] as $name) {
            $result = $this->jobs->run($name);
            $io->writeln(\sprintf('<info>%s</info>: %s', $name, json_encode($result)));
        }

        return Command::SUCCESS;
    }
}
