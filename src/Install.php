<?php

namespace Uax\WebmanMigrate;

use Symfony\Component\Console\Output\OutputInterface;

class Install
{
    public const WEBMAN_PLUGIN = true;

    private const PLUGIN_CONFIG_FILES = [
        'config/plugin/uax/webman-migrate/app.php',
        'config/plugin/uax/webman-migrate/command.php',
    ];
    private const MANIFEST_FILE = 'runtime/uax-webman-migrate/published.json';

    /**
     * Install plugin config so Webman can discover package commands.
     */
    public static function install(): void
    {
        foreach (self::PLUGIN_CONFIG_FILES as $file) {
            static::copyFile(static::sourcePath($file), base_path($file));
            echo 'Create ' . $file . PHP_EOL;
        }
    }

    /**
     * Update plugin config while keeping published resources user-controlled.
     */
    public static function update(): void
    {
        static::install();
    }

    /**
     * Remove plugin config and only package-managed published files that still match recorded hashes.
     */
    public static function uninstall(): void
    {
        foreach (self::PLUGIN_CONFIG_FILES as $file) {
            $pluginConfig = base_path($file);
            if (!is_file($pluginConfig)) {
                continue;
            }

            unlink($pluginConfig);
            static::removeEmptyDirectories(dirname($pluginConfig), base_path('config/plugin'));
            echo 'Remove ' . $file . PHP_EOL;
        }

        static::cleanupPublishedFiles();
    }

    public static function publish(bool $force = false, ?OutputInterface $output = null): void
    {
        $manifest = static::readManifest();

        $resources = [
            [
                'source' => static::sourcePath('stubs/migration.stub'),
                'destination' => base_path('databases/stubs/migration.stub'),
            ],
            [
                'source' => static::sourcePath('stubs/migration.create.stub'),
                'destination' => base_path('databases/stubs/migration.create.stub'),
            ],
            [
                'source' => static::sourcePath('stubs/migration.update.stub'),
                'destination' => base_path('databases/stubs/migration.update.stub'),
            ],
            [
                'source' => static::sourcePath('stubs/.gitkeep'),
                'destination' => base_path('databases/migrations/.gitkeep'),
            ],
        ];

        foreach ($resources as $resource) {
            $source = $resource['source'];
            $destination = $resource['destination'];
            $relative = static::toRelativePath($destination);

            if (is_file($destination) && !$force) {
                static::writeLine($output, sprintf('<comment>Skip</comment> %s already exists', $relative));
                continue;
            }

            static::copyFile($source, $destination);

            $manifest[$relative] = [
                'hash' => sha1_file($destination) ?: '',
            ];

            static::writeLine($output, sprintf('<info>Publish</info> %s', $relative));
        }

        static::writeManifest($manifest);
    }

    /**
     * @return array<string, array{hash:string}>
     */
    private static function readManifest(): array
    {
        $manifestFile = base_path(self::MANIFEST_FILE);
        if (!is_file($manifestFile)) {
            return [];
        }

        $data = json_decode((string) file_get_contents($manifestFile), true);

        return is_array($data) ? $data : [];
    }

    /**
     * @param array<string, array{hash:string}> $manifest
     */
    private static function writeManifest(array $manifest): void
    {
        $manifestFile = base_path(self::MANIFEST_FILE);
        $directory = dirname($manifestFile);
        if (!is_dir($directory)) {
            mkdir($directory, 0777, true);
        }

        file_put_contents(
            $manifestFile,
            json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
        );
    }

    private static function cleanupPublishedFiles(): void
    {
        $manifest = static::readManifest();
        if ($manifest === []) {
            static::cleanupManifestFile();
            return;
        }

        foreach ($manifest as $relative => $entry) {
            $path = base_path($relative);
            if (!is_file($path)) {
                continue;
            }

            $hash = sha1_file($path) ?: '';
            if (($entry['hash'] ?? '') !== '' && $hash === $entry['hash']) {
                unlink($path);
                echo 'Remove ' . $relative . PHP_EOL;
                static::removeEmptyDirectories(dirname($path), base_path('databases'));
                continue;
            }

            echo 'Keep modified file ' . $relative . PHP_EOL;
        }

        static::cleanupManifestFile();
    }

    private static function cleanupManifestFile(): void
    {
        $manifestFile = base_path(self::MANIFEST_FILE);
        if (is_file($manifestFile)) {
            unlink($manifestFile);
            static::removeEmptyDirectories(dirname($manifestFile), base_path('runtime'));
        }
    }

    private static function sourcePath(string $relativePath): string
    {
        return __DIR__ . DIRECTORY_SEPARATOR . $relativePath;
    }

    private static function copyFile(string $source, string $destination): void
    {
        $directory = dirname($destination);
        if (!is_dir($directory)) {
            mkdir($directory, 0777, true);
        }

        if (!copy($source, $destination)) {
            throw new \RuntimeException(sprintf('Unable to copy %s to %s', $source, $destination));
        }
    }

    private static function writeLine(?OutputInterface $output, string $line): void
    {
        if ($output) {
            $output->writeln($line);
            return;
        }

        echo strip_tags($line) . PHP_EOL;
    }

    private static function toRelativePath(string $path): string
    {
        $base = rtrim(base_path(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

        return str_starts_with($path, $base) ? substr($path, strlen($base)) : $path;
    }

    private static function removeEmptyDirectories(string $directory, string $stopAt): void
    {
        $stopAt = rtrim($stopAt, DIRECTORY_SEPARATOR);
        $directory = rtrim($directory, DIRECTORY_SEPARATOR);

        while ($directory !== '' && $directory !== $stopAt && is_dir($directory)) {
            $items = scandir($directory);
            if ($items === false || count($items) > 2) {
                break;
            }
            rmdir($directory);
            $directory = dirname($directory);
        }
    }
}
