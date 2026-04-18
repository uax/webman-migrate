<?php

namespace Uax\WebmanMigrate\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand('migrate', 'Run the database migrations')]
class MigrateCommand extends AbstractMigrationCommand
{
    protected function configure(): void
    {
        $this->configureMigrationOptions();
        $this->addOption('step', null, InputOption::VALUE_NONE, 'Force the migrations to be run so they can be rolled back individually');

        $this->setHelp(<<<'HELP'
Run all pending database migrations.

Examples:
  php webman migrate
  php webman migrate --database=mysql
  php webman migrate --path=databases/migrations/inventory
  php webman migrate --path=/abs/path/to/migrations --realpath
  php webman migrate --pretend
  php webman migrate --step
HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $connection = $this->databaseConnection($input);
            $paths = $this->resolveMigrationPaths($input);
            $pretend = (bool) $input->getOption('pretend');
            $schema = $this->schemaBuilder($connection);
            $files = $this->migrationFiles($paths);

            if ($files === []) {
                $output->writeln('<comment>No migrations found.</comment>');
                return self::SUCCESS;
            }

            if (!$pretend && !$this->migrationRepositoryExists($connection)) {
                $output->writeln(sprintf(
                    '<info>Creating migration table "%s".</info>',
                    $this->migrationsTable()
                ));
                $this->createMigrationRepository($connection);
            }

            $rows = $this->readMigrationRecords($connection);
            $rows = $this->bootstrapCreateMigrations($schema, $files, $rows);
            if (!$pretend && $rows !== [] && $this->readMigrationRecords($connection) === []) {
                foreach ($rows as $row) {
                    $this->logMigrationRun($connection, $row['migration'], $row['batch']);
                }
                $output->writeln('<info>Marked existing create-table migrations from the current schema.</info>');
            }

            $ran = array_column($rows, 'migration');
            $pending = array_filter(
                $files,
                static fn (string $name): bool => !in_array($name, $ran, true),
                ARRAY_FILTER_USE_KEY
            );

            if ($pending === []) {
                $output->writeln('<comment>No migrations to run.</comment>');
                return self::SUCCESS;
            }

            $lastBatch = $this->latestBatch($rows);
            $nextBatch = $lastBatch + 1;
            $stepMode = (bool) $input->getOption('step');

            foreach ($pending as $name => $file) {
                $migration = $this->migrationInstance($file);
                $output->writeln(sprintf('<comment>Migrating:</comment> %s', $name));
                $queries = $this->runMigration($migration, 'up', $schema, $pretend);

                if ($pretend) {
                    foreach ($queries as $query) {
                        if (isset($query['query']) && is_string($query['query'])) {
                            $output->writeln('  ' . $query['query']);
                        }
                    }
                    continue;
                }

                $batch = $stepMode ? $nextBatch++ : $nextBatch;
                $this->logMigrationRun($connection, $name, $batch);
                $output->writeln(sprintf('<info>Migrated:</info> %s', $name));
            }

            return self::SUCCESS;
        } catch (\Throwable $throwable) {
            return $this->renderThrowable($output, $throwable);
        }
    }
}
