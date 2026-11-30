<?php

namespace Thathoff\KirbyMigrations\Tests\Fixtures;

use Kirby\CLI\CLI;
use Kirby\Cms\App;
use Thathoff\KirbyMigrations\Migration;

class ExampleMigration extends Migration
{
    public function up(): void
    {
        MigrationLog::record('up', $this->getName());
    }

    public function kirby(): App
    {
        return $this->kirby;
    }

    public function cli(): CLI
    {
        return $this->cli;
    }
}
