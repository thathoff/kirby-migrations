<?php

namespace Thathoff\KirbyMigrations\Tests;

use Thathoff\KirbyMigrations\Tests\Fixtures\ExampleMigration;
use Thathoff\KirbyMigrations\Tests\Fixtures\MigrationLog;

class MigrationTest extends TestCase
{
    public function testGetNameReturnsShortClassName(): void
    {
        $migration = new ExampleMigration($this->app, $this->cli);

        $this->assertSame('ExampleMigration', $migration->getName());
    }

    public function testProvidesKirbyAndCliInstances(): void
    {
        $migration = new ExampleMigration($this->app, $this->cli);

        $this->assertSame($this->app, $migration->kirby());
        $this->assertSame($this->cli, $migration->cli());
    }

    public function testDownIsOptional(): void
    {
        $migration = new ExampleMigration($this->app, $this->cli);
        $migration->down();

        $this->assertSame([], MigrationLog::$calls);
    }
}
