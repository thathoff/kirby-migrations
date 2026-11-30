<?php

namespace Thathoff\KirbyMigrations\Tests;

use Exception;
use Kirby\Filesystem\Dir;
use RuntimeException;
use Thathoff\KirbyMigrations\Tests\Fixtures\MigrationLog;

class MigratorTest extends TestCase
{
    // ---------------------------------------------------------------------
    // Setup & configuration
    // ---------------------------------------------------------------------

    public function testThrowsIfStateFileIsNotWritable(): void
    {
        $this->createApp(['thathoff.migrations.dir' => $this->tmp . '/does-not-exist']);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('The migrations state file is not writable');

        $this->migrator();
    }

    public function testUsesSiteMigrationsDirByDefault(): void
    {
        $status = $this->migrator()->getStatus('migration_directories');

        $this->assertSame(['site' => $this->migrationsDir], $status);
    }

    public function testUsesCustomDirAndStateFileOptions(): void
    {
        $dir = $this->tmp . '/custom/migrations';
        $stateFile = $this->tmp . '/custom/state.json';
        Dir::make($dir);

        $this->createApp([
            'thathoff.migrations.dir' => $dir . '/', // trailing slash gets removed
            'thathoff.migrations.stateFile' => $stateFile,
        ]);

        $name = $this->writeMigration('20250101000000', dir: $dir);
        $migrator = $this->migrator();

        $this->assertSame(['site' => $dir], $migrator->getStatus('migration_directories'));
        $this->assertSame([$name], $migrator->getStatus('pending'));

        $migrator->applyPendingMigrations();

        $this->assertSame([$name], $this->readState($stateFile)['applied']);
        $this->assertFileDoesNotExist($this->stateFile);
    }

    // ---------------------------------------------------------------------
    // Status
    // ---------------------------------------------------------------------

    public function testStatusWithoutMigrations(): void
    {
        $this->assertSame([
            'migration_directories' => ['site' => $this->migrationsDir],
            'applied' => [],
            'missing' => [],
            'last_batch' => [],
            'pending' => [],
        ], $this->migrator()->getStatus());
    }

    public function testStatusListsPendingMigrationsSortedByName(): void
    {
        $second = $this->writeMigration('20250102000000');
        $first = $this->writeMigration('20250101000000');
        $third = $this->writeMigration('20250103000000');

        $this->assertSame([$first, $second, $third], $this->migrator()->getStatus('pending'));
    }

    public function testStatusIgnoresNonPhpFiles(): void
    {
        $name = $this->writeMigration('20250101000000');
        file_put_contents($this->migrationsDir . '/README.md', '# not a migration');

        $this->assertSame([$name], $this->migrator()->getStatus('pending'));
    }

    public function testStatusDistinguishesAppliedPendingAndMissing(): void
    {
        $applied = $this->writeMigration('20250101000000');
        $pending = $this->writeMigration('20250102000000');
        $this->writeState([$applied, 'Migration20240101000000Deleted'], [$applied]);

        $status = $this->migrator()->getStatus();

        $this->assertSame([$applied], $status['applied']);
        $this->assertSame([$pending], $status['pending']);
        $this->assertSame(['Migration20240101000000Deleted'], $status['missing']);
        $this->assertSame([$applied], $status['last_batch']);
    }

    public function testStatusTreatsInvalidStateFileAsEmpty(): void
    {
        $name = $this->writeMigration('20250101000000');
        file_put_contents($this->stateFile, 'this is not json');

        $this->assertSame([$name], $this->migrator()->getStatus('pending'));
        $this->assertSame([], $this->migrator()->getStatus('applied'));
    }

    public function testStatusThrowsForInvalidType(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Invalid status type: foo');

        $this->migrator()->getStatus('foo');
    }

    // ---------------------------------------------------------------------
    // Apply
    // ---------------------------------------------------------------------

    public function testApplyRunsPendingMigrationsInOrder(): void
    {
        $second = $this->writeMigration('20250102000000');
        $first = $this->writeMigration('20250101000000');

        $applied = $this->migrator()->applyPendingMigrations();

        $this->assertSame([$first, $second], $applied);
        $this->assertSame([['up', $first], ['up', $second]], MigrationLog::$calls);
        $this->assertSame(['applied' => [$first, $second], 'lastBatch' => [$first, $second]], $this->readState());
    }

    public function testApplyWithoutPendingMigrationsReturnsEmptyBatch(): void
    {
        $this->assertSame([], $this->migrator()->applyPendingMigrations());
        $this->assertSame([], MigrationLog::$calls);
    }

    public function testApplySkipsAlreadyAppliedMigrations(): void
    {
        $old = $this->writeMigration('20250101000000');
        $new = $this->writeMigration('20250102000000');
        $this->writeState([$old], [$old]);

        $applied = $this->migrator()->applyPendingMigrations();

        $this->assertSame([$new], $applied);
        $this->assertSame([['up', $new]], MigrationLog::$calls);
        // last batch only contains the newly applied migrations
        $this->assertSame(['applied' => [$old, $new], 'lastBatch' => [$new]], $this->readState());
    }

    public function testApplyTwiceDoesNotRunMigrationsAgain(): void
    {
        $name = $this->writeMigration('20250101000000');

        $this->migrator()->applyPendingMigrations();
        $applied = $this->migrator()->applyPendingMigrations();

        $this->assertSame([], $applied);
        $this->assertSame([['up', $name]], MigrationLog::$calls);
        $this->assertSame([$name], $this->readState()['applied']);
    }

    public function testApplyKeepsMissingMigrationsInState(): void
    {
        $name = $this->writeMigration('20250101000000');
        $this->writeState(['Migration20240101000000Deleted']);

        $this->migrator()->applyPendingMigrations();

        $this->assertSame(['Migration20240101000000Deleted', $name], $this->readState()['applied']);
    }

    public function testApplyStopsAtFailingMigrationAndKeepsPreviousOnes(): void
    {
        $first = $this->writeMigration('20250101000000');
        $failing = $this->writeMigration('20250102000000', 'Failing', up: 'throw new \RuntimeException("boom");');
        $third = $this->writeMigration('20250103000000');

        $migrator = $this->migrator();

        try {
            $migrator->applyPendingMigrations();
            $this->fail('Expected exception was not thrown');
        } catch (RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        $this->assertSame([['up', $first], ['up', $failing]], MigrationLog::$calls);
        $this->assertSame(['applied' => [$first], 'lastBatch' => [$first]], $this->readState());
        $this->assertSame([$failing, $third], $this->migrator()->getStatus('pending'));
    }

    public function testApplyThrowsIfClassNameDoesNotMatchFileName(): void
    {
        file_put_contents(
            $this->migrationsDir . '/Migration20250101000000WrongClass.php',
            '<?php namespace Thathoff\KirbyMigrations; class SomethingElse' . bin2hex(random_bytes(4)) . ' extends Migration { public function up(): void {} }'
        );

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Migration class not found: Thathoff\KirbyMigrations\Migration20250101000000WrongClass');

        $this->migrator()->applyPendingMigrations();
    }

    public function testApplyThrowsIfClassDoesNotExtendMigration(): void
    {
        $name = 'Migration20250101000000NoMigration' . bin2hex(random_bytes(4));
        file_put_contents(
            $this->migrationsDir . '/' . $name . '.php',
            '<?php namespace Thathoff\KirbyMigrations; class ' . $name . ' { public function up(): void {} }'
        );

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Migration class is not a subclass of Thathoff\KirbyMigrations\Migration');

        $this->migrator()->applyPendingMigrations();
    }

    // ---------------------------------------------------------------------
    // Rollback
    // ---------------------------------------------------------------------

    public function testRollbackRollsBackLastBatch(): void
    {
        $old = $this->writeMigration('20250101000000');
        $a = $this->writeMigration('20250102000000');
        $b = $this->writeMigration('20250103000000');
        $this->writeState([$old, $a, $b], [$a, $b]);

        $rolledBack = $this->migrator()->rollbackMigrations();

        $this->assertEqualsCanonicalizing([$a, $b], $rolledBack);
        $this->assertEqualsCanonicalizing([['down', $a], ['down', $b]], MigrationLog::$calls);
        $this->assertSame(['applied' => [$old], 'lastBatch' => []], $this->readState());
        $this->assertSame([$a, $b], $this->migrator()->getStatus('pending'));
    }

    public function testRollbackWithEmptyLastBatchDoesNothing(): void
    {
        $old = $this->writeMigration('20250101000000');
        $this->writeState([$old], []);

        $this->assertSame([], $this->migrator()->rollbackMigrations());
        $this->assertSame([], MigrationLog::$calls);
        $this->assertSame([$old], $this->migrator()->getStatus('applied'));
    }

    public function testRollbackSpecificMigration(): void
    {
        $a = $this->writeMigration('20250101000000');
        $b = $this->writeMigration('20250102000000');
        $this->writeState([$a, $b], [$b]);

        $rolledBack = $this->migrator()->rollbackMigrations([$a]);

        $this->assertSame([$a], $rolledBack);
        $this->assertSame([['down', $a]], MigrationLog::$calls);
        $this->assertSame(['applied' => [$b], 'lastBatch' => [$b]], $this->readState());
    }

    public function testRollbackStopsAtFailingMigration(): void
    {
        $failing = $this->writeMigration('20250101000000', 'Failing', down: 'throw new \RuntimeException("boom");');
        $other = $this->writeMigration('20250102000000');
        $this->writeState([$failing, $other], [$failing, $other]);

        try {
            $this->migrator()->rollbackMigrations();
            $this->fail('Expected exception was not thrown');
        } catch (RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        $this->assertSame(['applied' => [$failing, $other], 'lastBatch' => [$failing, $other]], $this->readState());
    }

    // ---------------------------------------------------------------------
    // Create
    // ---------------------------------------------------------------------

    public function testCreateWritesMigrationFileFromTemplate(): void
    {
        $file = $this->migrator()->create('add-new_field name');

        $this->assertSame($this->migrationsDir, dirname($file));
        $this->assertMatchesRegularExpression('/^Migration\d{14}AddNewFieldName\.php$/', basename($file));

        $name = basename($file, '.php');
        $content = (string)file_get_contents($file);
        $this->assertStringContainsString('namespace Thathoff\KirbyMigrations;', $content);
        $this->assertStringContainsString('class ' . $name . ' extends Migration', $content);
        $this->assertStringNotContainsString('MigrationName', $content);

        $this->assertSame([$name], $this->migrator()->getStatus('pending'));
    }

    public function testCreateRemovesSlashesFromName(): void
    {
        $file = $this->migrator()->create('../evil/name');

        $this->assertSame($this->migrationsDir, dirname($file));
        $this->assertMatchesRegularExpression('/^Migration\d{14}\.\.evilname\.php$/', basename($file));
    }

    public function testCreatedMigrationCanBeAppliedAndRolledBack(): void
    {
        $file = $this->migrator()->create('Generated' . bin2hex(random_bytes(4)));
        $name = basename($file, '.php');

        $this->assertSame([$name], $this->migrator()->applyPendingMigrations());
        $this->assertStringContainsString('Migration up', $this->output->get());
        $this->assertSame([$name], $this->migrator()->getStatus('applied'));
    }

    public function testCreateFallsBackToSiteForEmptyPluginName(): void
    {
        $file = $this->migrator()->create('Test', '');

        $this->assertSame($this->migrationsDir, dirname($file));
    }

    public function testCreateThrowsForPluginWithoutMigrations(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Plugin example/unknown does not have a migrations directory');

        $this->migrator()->create('Test', 'example/unknown');
    }

    public function testCreateInPluginMigrationsDir(): void
    {
        $plugin = $this->createPlugin('example/test', ['migrations' => true]);
        Dir::make($plugin->root() . '/migrations');
        $this->createApp(plugins: [$plugin]);

        $file = $this->migrator()->create('Test', 'example/test');

        $this->assertSame($plugin->root() . '/migrations', dirname($file));
    }

    // ---------------------------------------------------------------------
    // Plugin migrations
    // ---------------------------------------------------------------------

    public function testPluginMigrationDirectories(): void
    {
        $default = $this->createPlugin('example/default', ['migrations' => true]);
        Dir::make($default->root() . '/migrations');

        $customDir = $this->tmp . '/site/plugins/example-custom/classes/migrations';
        Dir::make($customDir);
        $custom = $this->createPlugin('example/custom', ['migrations' => $customDir]);

        // enabled, but the directory does not exist
        $missingDir = $this->createPlugin('example/missing-dir', ['migrations' => true]);

        // migrations not enabled
        $disabled = $this->createPlugin('example/disabled', []);
        Dir::make($disabled->root() . '/migrations');

        $this->createApp(plugins: [$default, $custom, $missingDir, $disabled]);

        $this->assertSame([
            'example/default' => $default->root() . '/migrations',
            'example/custom' => $customDir,
            'site' => $this->migrationsDir,
        ], $this->migrator()->getStatus('migration_directories'));
    }

    public function testAppliesAndRollsBackPluginMigrations(): void
    {
        $plugin = $this->createPlugin('example/test', ['migrations' => true]);
        $pluginMigration = $this->writeMigration('20250101000000', 'Plugin', dir: $plugin->root() . '/migrations');
        $siteMigration = $this->writeMigration('20250102000000', 'Site');
        $this->createApp(plugins: [$plugin]);

        $applied = $this->migrator()->applyPendingMigrations();

        $this->assertSame([$pluginMigration, $siteMigration], $applied);
        $this->assertSame([$pluginMigration, $siteMigration], $this->readState()['applied']);
    }

    public function testRollbackOfPluginMigration(): void
    {
        $plugin = $this->createPlugin('example/test', ['migrations' => true]);
        $pluginMigration = $this->writeMigration('20250101000000', 'Plugin', dir: $plugin->root() . '/migrations');
        $this->createApp(plugins: [$plugin]);
        $this->writeState([$pluginMigration], [$pluginMigration]);

        $this->assertSame([$pluginMigration], $this->migrator()->rollbackMigrations());
        $this->assertSame([['down', $pluginMigration]], MigrationLog::$calls);
    }
}
