<?php

namespace Uax\WebmanMigrate\Command;

use Doctrine\Inflector\InflectorFactory;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand('make:migration', 'Create a new migration file')]
class MakeMigrationCommand extends Command
{
    private const DEFAULT_PATH = 'databases/migrations';

    protected function configure(): void
    {
        $this->addArgument('name', InputArgument::OPTIONAL, 'The name of the migration');
        $this->addOption('create', null, InputOption::VALUE_REQUIRED, 'The table to be created');
        $this->addOption('table', null, InputOption::VALUE_REQUIRED, 'The table to migrate');
        $this->addOption('model', 'm', InputOption::VALUE_REQUIRED, 'Infer a create-table migration name from the model name');
        $this->addOption('path', null, InputOption::VALUE_REQUIRED, 'The location where the migration file should be created');
        $this->addOption('realpath', null, InputOption::VALUE_NONE, 'Indicate any provided migration file path is pre-resolved absolute');
        $this->addOption('fullpath', null, InputOption::VALUE_NONE, 'Output the full path of the migration');
        $this->addOption('force', 'f', InputOption::VALUE_NONE, 'Overwrite an existing file if the generated path already exists');

        $this->setHelp(<<<'HELP'
Create a new migration file with a Laravel-style timestamped filename.

Examples:
  php webman make:migration create_users_table
  php webman make:migration add_phone_to_customers_table --table=customers
  php webman make:migration create_purchase_orders_table --create=purchase_orders
  php webman make:migration --model=User
  php webman make:migration create_stock_logs_table --path=databases/migrations/inventory
HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $name = trim((string) $input->getArgument('name'));
        $create = $this->normalizeOption($input->getOption('create'));
        $table = $this->normalizeOption($input->getOption('table'));
        $model = $this->normalizeOption($input->getOption('model'));
        $path = $this->normalizeOption($input->getOption('path'));
        $useRealPath = (bool) $input->getOption('realpath');
        $showFullPath = (bool) $input->getOption('fullpath');
        $force = (bool) $input->getOption('force');

        if ($name === '' && $model === null) {
            $output->writeln('<error>The migration name is required unless --model is provided.</error>');
            return self::FAILURE;
        }

        if ($create !== null && $table !== null) {
            $output->writeln('<error>The --create and --table options cannot be used together.</error>');
            return self::FAILURE;
        }

        $directory = $this->resolveTargetDirectory($path, $useRealPath);
        if ($directory === null) {
            $output->writeln('<error>The migration path is invalid.</error>');
            return self::FAILURE;
        }

        if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
            $output->writeln(sprintf('<error>Unable to create migration directory: %s</error>', $directory));
            return self::FAILURE;
        }

        $migrationName = $this->normalizeMigrationName(
            $name !== '' ? $name : $this->migrationNameFromModel($model ?? '')
        );
        if ($migrationName === '') {
            $output->writeln('<error>The migration name contains no valid characters.</error>');
            return self::FAILURE;
        }

        [$stubType, $tableName] = $this->resolveStubContext(
            $migrationName,
            $create,
            $table,
            $model !== null ? $this->tableNameFromModel($model) : null
        );

        $filename = sprintf('%s_%s.php', date('Y_m_d_His'), $migrationName);
        $file = $directory . DIRECTORY_SEPARATOR . $filename;

        if (is_file($file) && !$force) {
            $output->writeln(sprintf('<error>Migration already exists: %s</error>', $showFullPath ? $file : $this->relativePath($file)));
            return self::FAILURE;
        }

        $contents = $this->buildStub($stubType, $tableName);
        if (file_put_contents($file, $contents) === false) {
            $output->writeln(sprintf('<error>Unable to write migration file: %s</error>', $file));
            return self::FAILURE;
        }

        $output->writeln(sprintf(
            '<info>Migration created:</info> %s',
            $showFullPath ? $file : $this->relativePath($file)
        ));

        return self::SUCCESS;
    }

    private function normalizeOption(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    private function resolveTargetDirectory(?string $path, bool $useRealPath): ?string
    {
        if ($path === null) {
            return base_path(self::DEFAULT_PATH);
        }

        $normalized = $this->normalizePath($path);
        if ($normalized === '') {
            return null;
        }

        if ($useRealPath) {
            return $normalized;
        }

        return base_path($normalized);
    }

    private function normalizePath(string $path): string
    {
        $path = trim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path));

        if ($path === '') {
            return '';
        }

        return rtrim($path, DIRECTORY_SEPARATOR);
    }

    private function normalizeMigrationName(string $name): string
    {
        $name = trim($name);
        $name = str_replace(['-', ' '], '_', $name);
        $name = preg_replace('/([a-z\d])([A-Z])/', '$1_$2', $name) ?? $name;
        $name = strtolower($name);
        $name = preg_replace('/[^a-z0-9_]+/', '_', $name) ?? $name;
        $name = preg_replace('/_+/', '_', $name) ?? $name;

        return trim($name, '_');
    }

    private function resolveStubContext(string $migrationName, ?string $create, ?string $table, ?string $modelTable): array
    {
        if ($create !== null) {
            return ['create', $this->normalizeTableName($create)];
        }

        if ($table !== null) {
            return ['update', $this->normalizeTableName($table)];
        }

        if ($modelTable !== null) {
            return ['create', $this->normalizeTableName($modelTable)];
        }

        if (preg_match('/^create_(.+)_table$/', $migrationName, $matches) === 1) {
            return ['create', $this->normalizeTableName($matches[1])];
        }

        if (preg_match('/^(?:add|remove)_.+_(?:to|from)_(.+)_table$/', $migrationName, $matches) === 1) {
            return ['update', $this->normalizeTableName($matches[1])];
        }

        return ['blank', null];
    }

    private function normalizeTableName(string $table): string
    {
        $table = strtolower(trim($table));
        $table = str_replace(['-', ' '], '_', $table);
        $table = preg_replace('/[^a-z0-9_]+/', '_', $table) ?? $table;
        $table = preg_replace('/_+/', '_', $table) ?? $table;

        return trim($table, '_');
    }

    private function migrationNameFromModel(string $model): string
    {
        $table = $this->tableNameFromModel($model);

        return $table === '' ? '' : 'create_' . $table . '_table';
    }

    private function tableNameFromModel(string $model): string
    {
        $model = trim(str_replace('\\', '/', $model));
        $model = trim($model, '/');

        if ($model === '') {
            return '';
        }

        $segments = array_values(array_filter(explode('/', $model), static fn (string $segment): bool => $segment !== ''));
        $className = end($segments);
        if ($className === false || $className === '') {
            return '';
        }

        $className = preg_replace('/[^A-Za-z0-9]/', '', $className) ?? '';
        if ($className === '') {
            return '';
        }

        $inflector = InflectorFactory::create()->build();
        $table = $inflector->pluralize($className);
        $table = preg_replace('/(?<!^)[A-Z]/', '_$0', $table) ?? $table;

        return $this->normalizeTableName($table);
    }

    private function buildStub(string $stubType, ?string $table): string
    {
        $stubFile = match ($stubType) {
            'create' => 'migration.create.stub',
            'update' => 'migration.update.stub',
            default => 'migration.stub',
        };

        $stubPath = $this->resolveStubPath($stubFile);
        $stub = file_get_contents($stubPath);

        if ($stub === false) {
            throw new \RuntimeException(sprintf('Unable to read migration stub: %s', $stubPath));
        }

        return str_replace('{{ table }}', $table ?? 'table_name', $stub);
    }

    private function resolveStubPath(string $stubFile): string
    {
        $projectStub = base_path('databases' . DIRECTORY_SEPARATOR . 'stubs' . DIRECTORY_SEPARATOR . $stubFile);
        if (is_file($projectStub)) {
            return $projectStub;
        }

        $packageStub = __DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'stubs' . DIRECTORY_SEPARATOR . $stubFile;
        if (is_file($packageStub)) {
            return $packageStub;
        }

        throw new \RuntimeException(sprintf('Migration stub not found: %s', $stubFile));
    }

    private function relativePath(string $path): string
    {
        $basePath = rtrim(base_path(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

        if (str_starts_with($path, $basePath)) {
            return substr($path, strlen($basePath));
        }

        return $path;
    }
}
