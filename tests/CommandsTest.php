<?php

namespace Thathoff\KirbyMigrations\Tests;

use Thathoff\KirbyMigrations\Tests\Fixtures\MigrationLog;

class CommandsTest extends TestCase
{
    /**
     * Loads a command definition, parses the given CLI arguments and runs it
     *
     * @param string[] $argv
     */
    private function runCommand(string $command, array $argv = []): string
    {
        $definition = require __DIR__ . '/../commands/' . $command . '.php';

        $arguments = $this->cli->climate()->arguments;
        $arguments->add($definition['args']);
        $arguments->parse(['kirby', ...$argv]);

        $definition['command']($this->cli);

        return $this->output->get();
    }

    public function testCommandsAreRegisteredByPlugin(): void
    {
        require __DIR__ . '/../index.php';
        $plugin = $this->app->plugin('thathoff/migrations');

        $this->assertNotNull($plugin);
        $this->assertSame(
            ['migrations', 'migrations:apply', 'migrations:create', 'migrations:status', 'migrations:rollback'],
            array_keys($plugin->extends()['commands'])
        );
    }

    public function testStatusCommand(): void
    {
        $applied = $this->writeMigration('20250101000000');
        $pending = $this->writeMigration('20250102000000');
        $this->writeState([$applied], [$applied]);

        $output = $this->runCommand('status');

        $this->assertStringContainsString('Kirby Migrations Status', $output);
        $this->assertStringContainsString('Migration Directories:', $output);
        $this->assertStringContainsString($this->migrationsDir, $output);
        $this->assertMatchesRegularExpression('/Applied:\s+' . $applied . '/', $output);
        $this->assertMatchesRegularExpression('/Missing:\s+No migrations found\./', $output);
        $this->assertMatchesRegularExpression('/Pending:\s+' . $pending . '/', $output);
    }

    public function testApplyCommandWithoutPendingMigrations(): void
    {
        $output = $this->runCommand('apply', ['--force']);

        $this->assertStringContainsString('No new migrations available.', $output);
    }

    public function testApplyCommandWithForce(): void
    {
        $a = $this->writeMigration('20250101000000');
        $b = $this->writeMigration('20250102000000');

        $output = $this->runCommand('apply', ['-f']);

        $this->assertStringContainsString('The following migration(s) will be applied:', $output);
        $this->assertStringContainsString($a, $output);
        $this->assertStringContainsString('Applied 2 migration(s).', $output);
        $this->assertSame([['up', $a], ['up', $b]], MigrationLog::$calls);
    }

    public function testCreateCommand(): void
    {
        $output = $this->runCommand('create', ['MyMigration']);

        $files = glob($this->migrationsDir . '/Migration*MyMigration.php') ?: [];
        $this->assertCount(1, $files);
        $this->assertStringContainsString('Created migration: ' . $files[0], $output);
    }

    public function testCreateCommandForPlugin(): void
    {
        $plugin = $this->createPlugin('example/test', ['migrations' => true]);
        mkdir($plugin->root() . '/migrations');
        $this->createApp(plugins: [$plugin]);

        $this->runCommand('create', ['MyMigration', 'example/test']);

        $this->assertCount(1, glob($plugin->root() . '/migrations/Migration*MyMigration.php') ?: []);
        $this->assertCount(0, glob($this->migrationsDir . '/*.php') ?: []);
    }

    public function testRollbackCommandWithoutMigrations(): void
    {
        $output = $this->runCommand('rollback', ['--force']);

        $this->assertStringContainsString('No migrations found to rollback.', $output);
    }

    public function testRollbackCommandRollsBackLastBatch(): void
    {
        $old = $this->writeMigration('20250101000000');
        $last = $this->writeMigration('20250102000000');
        $this->writeState([$old, $last], [$last]);

        $output = $this->runCommand('rollback', ['--force']);

        $this->assertStringContainsString('The following migration(s) will be rolled back:', $output);
        $this->assertStringContainsString('Rolled back 1 migration(s).', $output);
        $this->assertSame([['down', $last]], MigrationLog::$calls);
        $this->assertSame([$old], $this->readState()['applied']);
    }

    public function testRollbackCommandForSpecificMigration(): void
    {
        $old = $this->writeMigration('20250101000000');
        $last = $this->writeMigration('20250102000000');
        $this->writeState([$old, $last], [$last]);

        $output = $this->runCommand('rollback', [$old, '-f']);

        $this->assertStringContainsString('Rolled back 1 migration(s).', $output);
        $this->assertSame([['down', $old]], MigrationLog::$calls);
        $this->assertSame(['applied' => [$last], 'lastBatch' => [$last]], $this->readState());
    }
}
