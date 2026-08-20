<?php

declare(strict_types=1);

use Dotenv\Dotenv;

$root = dirname(__DIR__);

require $root . '/vendor/autoload.php';

Dotenv::createImmutable($root)->safeLoad();

$testDatabase = (string) ($_ENV['TEST_DB_DATABASE'] ?? 'crypto_simulator_test');

if ($testDatabase === '' || $testDatabase === (string) ($_ENV['DB_DATABASE'] ?? '')) {
    throw new RuntimeException('TEST_DB_DATABASE debe ser una base distinta de DB_DATABASE.');
}

$_ENV['DB_DATABASE'] = $testDatabase;
$_SERVER['DB_DATABASE'] = $testDatabase;

require $root . '/bootstrap/app.php';
