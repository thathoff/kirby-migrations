<?php

namespace Thathoff\KirbyMigrations\Tests;

use Kirby\CLI\CLI;
use Kirby\Cms\App;
use Kirby\Filesystem\Dir;
use Kirby\Plugin\Plugin;
use League\CLImate\Util\Writer\Buffer;
use PHPUnit\Framework\TestCase as BaseTestCase;
use Thathoff\KirbyMigrations\Migrator;
use Thathoff\KirbyMigrations\Tests\Fixtures\MigrationLog;

abstract class TestCase extends BaseTestCase
{
    protected string $tmp;
    protected string $migrationsDir;
    protected string $stateFile;
    protected App $app;
    protected CLI $cli;
    protected Buffer $output;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/kirby-migrations-test-' . bin2hex(random_bytes(6));
        $this->migrationsDir = $this->tmp . '/site/migrations';
        $this->stateFile = $this->migrationsDir . '/.migrations';

        Dir::make($this->migrationsDir);
        MigrationLog::reset();

        $this->createApp();
    }

    protected function tearDown(): void
    {
        Dir::remove($this->tmp);
        App::destroy();
    }

    /**
     * Creates a fresh Kirby instance (and CLI instance) inside the temp directory
     *
     * @param array<string, mixed> $options
     * @param array<Plugin|\Kirby\Cms\Plugin> $plugins
     */
    protected function createApp(array $options = [], array $plugins = []): App
    {
        $this->app = new App([
            'roots' => [
                'index' => $this->tmp,
                'site' => $this->tmp . '/site',
                'plugins' => $this->tmp . '/site/plugins',
            ],
            'options' => $options,
        ]);

        // always overwrite the static plugin registry so tests don’t leak into each other
        $plugins = array_combine(array_map(fn ($plugin) => $plugin->name(), $plugins), $plugins);
        $this->app->plugins($plugins);

        $this->cli = new CLI();
        $this->cli->climate()->forceAnsiOff();
        $this->output = new Buffer();
        $this->cli->climate()->output->add('buffer', $this->output);
        $this->cli->climate()->output->defaultTo('buffer');

        return $this->app;
    }

    /**
     * @param array<string, mixed> $extends
     */
    protected function createPlugin(string $name, array $extends, ?string $root = null): Plugin|\Kirby\Cms\Plugin
    {
        $root ??= $this->tmp . '/site/plugins/' . str_replace('/', '-', $name);
        Dir::make($root);

        // Kirby 5+
        if (class_exists(Plugin::class)) {
            return new Plugin(name: $name, extends: $extends, root: $root);
        }

        // Kirby 4 expects the root inside the extends array
        return new \Kirby\Cms\Plugin($name, [...$extends, 'root' => $root]);
    }

    protected function migrator(): Migrator
    {
        return new Migrator($this->cli);
    }

    /**
     * Writes a migration file and returns the migration name.
     *
     * Every migration gets a random suffix because migration files are
     * loaded with `require` and class names must be unique per process.
     */
    protected function writeMigration(
        string $timestamp,
        string $label = 'Test',
        ?string $dir = null,
        string $up = '',
        string $down = '',
    ): string {
        $dir ??= $this->migrationsDir;
        $name = 'Migration' . $timestamp . $label . bin2hex(random_bytes(4));

        $code = <<<PHP
            <?php

            namespace Thathoff\KirbyMigrations;

            use Thathoff\KirbyMigrations\Tests\Fixtures\MigrationLog;

            class {$name} extends Migration
            {
                public function up(): void
                {
                    MigrationLog::record('up', \$this->getName());
                    {$up}
                }

                public function down(): void
                {
                    MigrationLog::record('down', \$this->getName());
                    {$down}
                }
            }
            PHP;

        Dir::make($dir);
        file_put_contents($dir . '/' . $name . '.php', $code);

        return $name;
    }

    /**
     * @param string[] $applied
     * @param string[] $lastBatch
     */
    protected function writeState(array $applied, array $lastBatch = [], ?string $file = null): void
    {
        file_put_contents($file ?? $this->stateFile, json_encode([
            'applied' => $applied,
            'lastBatch' => $lastBatch,
        ]));
    }

    /**
     * @return array{applied: string[], lastBatch: string[]}
     */
    protected function readState(?string $file = null): array
    {
        $file ??= $this->stateFile;
        $this->assertFileExists($file);

        return json_decode((string)file_get_contents($file), true);
    }
}
