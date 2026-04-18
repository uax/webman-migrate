<?php

namespace Uax\WebmanMigrate\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand('migrate:status', 'Show the status of each migration')]
class MigrateStatusCommand extends AbstractMigrationCommand
{
    protected function configure(): void
    {
        $this->addOption('database', 'd', InputOption::VALUE_REQUIRED, 'The database connection to use');
        $this->addOption('path', null, InputOption::VALUE_OPTIONAL | InputOption::VALUE_IS_ARRAY, 'The path(s) to the migration files');
        $this->addOption('realpath', null, InputOption::VALUE_NONE, 'Indicate any provided migration file paths are pre-resolved absolute paths');

        $this->setHelp(<<<'HELP'
Show the status of all discovered migration files.

Examples:
  php webman migrate:status
  php webman migrate:status --database=mysql
  php webman migrate:status --path=databases/migrations/inventory
HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $connection = $this->databaseConnection($input);
            $paths = $this->resolveMigrationPaths($input);
            $files = $this->migrationFiles($paths);

            if ($files === []) {
                $output->writeln('<info>No migrations found.</info>');
                return self::SUCCESS;
            }

            $rows = $this->readMigrationRecords($connection);
            $rows = $this->bootstrapCreateMigrations($this->schemaBuilder($connection), $files, $rows);

            $batches = [];
            foreach ($rows as $row) {
                $batches[$row['migration']] = $row['batch'];
            }

            $table = new Table($output);
            $table->setHeaders(['Migration', 'Status']);
            $table->setRows(array_map(
                static fn (string $name): array => [
                    $name,
                    array_key_exists($name, $batches) ? sprintf('[%d] Ran', (int) $batches[$name]) : 'Pending',
                ],
                array_keys($files)
            ));
            $table->render();

            return self::SUCCESS;
        } catch (\Throwable $throwable) {
            return $this->renderThrowable($output, $throwable);
        }
    }
}
