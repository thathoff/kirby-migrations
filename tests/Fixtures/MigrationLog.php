<?php

namespace Thathoff\KirbyMigrations\Tests\Fixtures;

/**
 * Collects calls of up() and down() of generated test migrations
 */
class MigrationLog
{
    /**
     * @var array<int, array{0: string, 1: string}>
     */
    public static array $calls = [];

    public static function record(string $direction, string $name): void
    {
        static::$calls[] = [$direction, $name];
    }

    public static function reset(): void
    {
        static::$calls = [];
    }
}
