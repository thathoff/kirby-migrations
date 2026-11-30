<?php

require_once __DIR__ . '/../vendor/autoload.php';

require_once __DIR__ . '/../src/Migration.php';
require_once __DIR__ . '/../src/Migrator.php';

// Kirby would otherwise register Whoops error handlers for every App instance
Kirby\Cms\App::$enableWhoops = false;
