<?php

namespace Uax\WebmanMigrate\Command;

use Uax\WebmanMigrate\Install;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand('migrate:publish', 'Publish migration stubs and directories to the project')]
class MigratePublishCommand extends Command
{
    protected function configure(): void
    {
        $this->addOption('force', 'f', InputOption::VALUE_NONE, 'Overwrite existing published files');

        $this->setHelp(<<<'HELP'
Publish project-level migration resources.

Examples:
  php webman migrate:publish
  php webman migrate:publish --force
HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            Install::publish((bool) $input->getOption('force'), $output);
            return self::SUCCESS;
        } catch (\Throwable $throwable) {
            $output->writeln(sprintf('<error>%s</error>', $throwable->getMessage()));
            return self::FAILURE;
        }
    }
}
