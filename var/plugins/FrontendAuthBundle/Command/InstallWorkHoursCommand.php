<?php

namespace KimaiPlugin\FrontendAuthBundle\Command;

use KimaiPlugin\FrontendAuthBundle\Service\WorkHoursStore;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Creates the work hours tables. They are also created on first use; this lets start-up scripts do it up front.
 */
#[AsCommand(name: 'kimai:bundle:workhours:install', description: 'Create the work hours tables of the frontend plugin')]
final class InstallWorkHoursCommand extends Command
{
    public function __construct(private readonly WorkHoursStore $store)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $created = $this->store->install();
        $output->writeln($created === [] ? '<info>Work hours tables already exist.</info>' : '<info>Created ' . implode(', ', $created) . '.</info>');

        return Command::SUCCESS;
    }
}
