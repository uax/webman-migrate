<?php

namespace Uax\WebmanMigrate\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand('migrate:rollback', 'Rollback the last database migration')]
class MigrateRollbackCommand extends AbstractMigrationCommand
{
    protected function configure(): void
    {
        $this->configureMigrationOptions(withStep: true, withBatch: true);

        $this->setHelp(<<<'HELP'
Rollback the most recent batch of database migrations.

Examples:
  php webman migrate:rollback
  php webman migrate:rollback --step=2
  php webman migrate:rollback --batch=3
  php webman migrate:rollback --database=mysql
  php webman migrate:rollback --pretend
HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $connection = $this->databaseConnection($input);
            $step = $this->parsePositiveIntOption($input, 'step');
            $batch = $this->parsePositiveIntOption($input, 'batch');
            $paths = $this->resolveMigrationPaths($input);
            $files = $this->migrationFiles($paths);
            $rows = $this->readMigrationRecords($connection);

            if ($rows === []) {
                $output->writeln('<comment>No rollbacks to run.</comment>');
                return self::SUCCESS;
            }

            $schema = $this->schemaBuilder($connection);
            $pretend = (bool) $input->getOption('pretend');

            if ($step !== null) {
                usort($rows, static function (array $left, array $right): int {
                    return [$right['batch'], $right['migration']] <=> [$left['batch'], $left['migration']];
                });
                $targets = array_slice($rows, 0, $step);
            } elseif ($batch !== null) {
                $targets = array_values(array_filter(
                    $rows,
                    static fn (array $row): bool => $row['batch'] === $batch
                ));
                usort($targets, static fn (array $left, array $right): int => $right['migration'] <=> $left['migration']);
            } else {
                $latestBatch = $this->latestBatch($rows);
                $targets = array_values(array_filter(
                    $rows,
                    static fn (array $row): bool => $row['batch'] === $latestBatch
                ));
                usort($targets, static fn (array $left, array $right): int => $right['migration'] <=> $left['migration']);
            }

            if ($targets === []) {
                $output->writeln('<comment>No rollbacks to run.</comment>');
                return self::SUCCESS;
            }

            foreach ($targets as $target) {
                $name = $target['migration'];
                $file = $files[$name] ?? null;

                if ($file === null) {
                    $output->writeln(sprintf('<error>Migration file not found: %s</error>', $name));
                    return self::FAILURE;
                }

                $migration = $this->migrationInstance($file);
                $output->writeln(sprintf('<comment>Rolling back:</comment> %s', $name));
                $queries = $this->runMigration($migration, 'down', $schema, $pretend);

                if ($pretend) {
                    foreach ($queries as $query) {
                        if (isset($query['query']) && is_string($query['query'])) {
                            $output->writeln('  ' . $query['query']);
                        }
                    }
                    continue;
                }

                $output->writeln(sprintf('<info>Rolled back:</info> %s', $name));
                $this->deleteMigrationRecord($connection, $name);
            }

            return self::SUCCESS;
        } catch (\Throwable $throwable) {
            return $this->renderThrowable($output, $throwable);
        }
    }
}
