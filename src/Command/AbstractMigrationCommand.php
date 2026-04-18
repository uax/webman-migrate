<?php

namespace Uax\WebmanMigrate\Command;

use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Fluent;
use ReflectionMethod;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Webman\Database\Manager as Capsule;

abstract class AbstractMigrationCommand extends Command
{
    private const DEFAULT_MIGRATION_PATH = 'databases/migrations';
    private const DEFAULT_MIGRATIONS_TABLE = 'migrations';

    protected function configureMigrationOptions(bool $withStep = false, bool $withBatch = false): void
    {
        $this->addOption('database', 'd', InputOption::VALUE_REQUIRED, 'The database connection to use');
        $this->addOption('path', null, InputOption::VALUE_OPTIONAL | InputOption::VALUE_IS_ARRAY, 'The path(s) to the migration files');
        $this->addOption('realpath', null, InputOption::VALUE_NONE, 'Indicate any provided migration file paths are pre-resolved absolute paths');
        $this->addOption('pretend', null, InputOption::VALUE_NONE, 'Dump the SQL queries that would be run');

        if ($withStep) {
            $this->addOption('step', null, InputOption::VALUE_REQUIRED, 'The number of migrations to be reverted or to run individually');
        }

        if ($withBatch) {
            $this->addOption('batch', null, InputOption::VALUE_REQUIRED, 'The batch of migrations to be reverted');
        }
    }

    /**
     * @return array<int, string>
     */
    protected function resolveMigrationPaths(InputInterface $input): array
    {
        return $this->resolvePaths(
            $input->getOption('path'),
            (bool) $input->getOption('realpath')
        );
    }

    protected function databaseConnection(InputInterface $input): ?string
    {
        $database = $input->getOption('database');

        return is_string($database) && trim($database) !== '' ? trim($database) : null;
    }

    /**
     * @param array<int, mixed>|string|null $paths
     * @return array<int, string>
     */
    protected function resolvePaths(array|string|null $paths, bool $realpath = false): array
    {
        $paths = is_array($paths) ? $paths : ($paths !== null ? [$paths] : []);
        $paths = array_values(array_filter(array_map(
            static fn (mixed $path): ?string => is_string($path) && trim($path) !== '' ? trim($path) : null,
            $paths
        )));

        if ($paths === []) {
            $paths = $this->configuredPaths();
        }

        return array_values(array_unique(array_map(
            fn (string $path): string => $this->normalizePath($path, $realpath),
            $paths
        )));
    }

    /**
     * @return array<int, string>
     */
    protected function configuredPaths(): array
    {
        return [base_path(self::DEFAULT_MIGRATION_PATH)];
    }

    protected function schemaBuilder(?string $connection): Builder
    {
        return $this->connection($connection)->getSchemaBuilder();
    }

    protected function connection(?string $connection): Connection
    {
        return $this->makeCapsule($connection)->getDatabaseManager()->connection();
    }

    /**
     * @return array<int, array{batch:int,migration:string}>
     */
    protected function readMigrationRecords(?string $connection): array
    {
        if (!$this->migrationRepositoryExists($connection)) {
            return [];
        }

        return array_map(
            static fn (object $row): array => [
                'batch' => (int) $row->batch,
                'migration' => (string) $row->migration,
            ],
            $this->migrationTableQuery($connection)
                ->orderBy('batch', 'asc')
                ->orderBy('migration', 'asc')
                ->get()
                ->all()
        );
    }

    protected function migrationRepositoryExists(?string $connection): bool
    {
        return $this->schemaBuilder($connection)->hasTable($this->migrationsTable());
    }

    protected function createMigrationRepository(?string $connection): void
    {
        if ($this->migrationRepositoryExists($connection)) {
            return;
        }

        $this->schemaBuilder($connection)->create($this->migrationsTable(), function (Blueprint $table): void {
            $table->increments('id');
            $table->string('migration');
            $table->integer('batch');
        });
    }

    protected function logMigrationRun(?string $connection, string $migration, int $batch): void
    {
        $this->migrationTableQuery($connection)->insert([
            'migration' => $migration,
            'batch' => $batch,
        ]);
    }

    protected function deleteMigrationRecord(?string $connection, string $migration): void
    {
        $this->migrationTableQuery($connection)->where('migration', $migration)->delete();
    }

    protected function migrationsTable(): string
    {
        return self::DEFAULT_MIGRATIONS_TABLE;
    }

    protected function migrationTableQuery(?string $connection)
    {
        return $this->connection($connection)->table($this->migrationsTable())->useWritePdo();
    }

    /**
     * @param array<int, string> $paths
     * @return array<string, string>
     */
    protected function migrationFiles(array $paths): array
    {
        $files = [];
        foreach ($paths as $path) {
            $matches = glob($path . DIRECTORY_SEPARATOR . '*_*.php') ?: [];
            foreach ($matches as $file) {
                $name = $this->migrationName($file);
                $files[$name] = $file;
            }
        }

        ksort($files);

        return $files;
    }

    protected function migrationName(string $path): string
    {
        return str_replace('.php', '', basename($path));
    }

    protected function migrationInstance(string $file): object
    {
        $migration = require $file;
        if (!is_object($migration)) {
            throw new \RuntimeException(sprintf('Migration file must return an object: %s', $file));
        }

        return $migration;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function runMigration(object $migration, string $method, Builder $schema, bool $pretend = false): array
    {
        if (!method_exists($migration, $method)) {
            return [];
        }

        $callback = function () use ($migration, $method, $schema): void {
            $reflection = new ReflectionMethod($migration, $method);
            if ($reflection->getNumberOfParameters() > 0) {
                $migration->{$method}($schema);
                return;
            }

            $migration->{$method}();
        };

        if ($pretend) {
            return $schema->getConnection()->pretend($callback);
        }

        $callback();

        return [];
    }

    /**
     * @param array<int, array{batch:int,migration:string}> $rows
     */
    protected function latestBatch(array $rows): int
    {
        if ($rows === []) {
            return 0;
        }

        return max(array_column($rows, 'batch'));
    }

    /**
     * @param array<string, string> $files
     * @param array<int, array{batch:int,migration:string}> $rows
     * @return array<int, array{batch:int,migration:string}>
     */
    protected function bootstrapCreateMigrations(Builder $schema, array $files, array $rows): array
    {
        if ($rows !== []) {
            return $rows;
        }

        $detected = [];
        foreach ($files as $name => $file) {
            unset($file);

            if (!preg_match('/^\d+_create_(.+)_table$/', $name, $matches)) {
                continue;
            }

            $table = $matches[1];
            if ($schema->hasTable($table)) {
                $detected[] = [
                    'batch' => 1,
                    'migration' => $name,
                ];
            }
        }

        return $detected;
    }

    protected function resolveConnectionName(?string $connection): string
    {
        $connection = is_string($connection) ? trim($connection) : '';

        if ($connection !== '') {
            return $connection;
        }

        $default = config('database.default');
        if (!is_string($default) || $default === '') {
            throw new \RuntimeException('Database default connection is not configured.');
        }

        return $default;
    }

    protected function makeCapsule(?string $connection): Capsule
    {
        $resolvedConnection = $this->resolveConnectionName($connection);
        $connections = config('database.connections', []);

        if (!is_array($connections) || !isset($connections[$resolvedConnection]) || !is_array($connections[$resolvedConnection])) {
            throw new \RuntimeException(sprintf('Database connection "%s" is not configured.', $resolvedConnection));
        }

        $container = new Container();
        $container->instance('config', new Fluent([
            'database' => [
                'default' => $resolvedConnection,
                'connections' => [
                    $resolvedConnection => $connections[$resolvedConnection],
                ],
            ],
        ]));

        $capsule = new Capsule($container);
        $capsule->addConnection($connections[$resolvedConnection], $resolvedConnection);
        $capsule->getDatabaseManager()->setDefaultConnection($resolvedConnection);

        return $capsule;
    }

    protected function normalizePath(string $path, bool $realpath): string
    {
        $path = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, trim($path));

        if ($path === '') {
            return $path;
        }

        if ($realpath || $this->isAbsolutePath($path)) {
            return rtrim($path, DIRECTORY_SEPARATOR);
        }

        return rtrim(base_path($path), DIRECTORY_SEPARATOR);
    }

    protected function isAbsolutePath(string $path): bool
    {
        if ($path === '') {
            return false;
        }

        if ($path[0] === DIRECTORY_SEPARATOR) {
            return true;
        }

        return (bool) preg_match('/^[A-Za-z]:[\\\\\\/]/', $path);
    }

    protected function parsePositiveIntOption(InputInterface $input, string $name): ?int
    {
        $value = $input->getOption($name);

        if ($value === null || $value === false || $value === '') {
            return null;
        }

        if (!is_scalar($value) || !preg_match('/^\d+$/', (string) $value)) {
            throw new \InvalidArgumentException(sprintf('The --%s option must be a positive integer.', $name));
        }

        $number = (int) $value;

        return $number > 0 ? $number : null;
    }

    protected function renderThrowable(OutputInterface $output, \Throwable $throwable): int
    {
        $output->writeln(sprintf('<error>%s</error>', $throwable->getMessage()));

        if ($output->isVerbose()) {
            $output->writeln($throwable->getTraceAsString());
        }

        return self::FAILURE;
    }
}
