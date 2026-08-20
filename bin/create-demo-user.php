#!/usr/bin/env php
<?php

declare(strict_types=1);

use App\Auth\Application\RegisterUser;
use App\Shared\Config\Env;
use App\Shared\Infrastructure\Database;

require dirname(__DIR__) . '/bootstrap/app.php';

$pdo = Database::connection();
$email = mb_strtolower(Env::string('DEMO_USER_EMAIL', 'demo@cryptosimulator.local'));
$exists = $pdo->prepare('SELECT id FROM users WHERE email = :email LIMIT 1');
$exists->execute(['email' => $email]);
$userId = $exists->fetchColumn();

if ($userId !== false) {
    fwrite(STDOUT, sprintf("Demo user already exists with ID %d.\n", (int) $userId));
    exit(0);
}

$userId = (new RegisterUser($pdo))->execute(
    Env::string('DEMO_USER_NAME', 'Usuario Demo'),
    $email,
    Env::string('DEMO_USER_PASSWORD', 'DemoTFM2026!'),
    Env::string('DEFAULT_INITIAL_BALANCE', '10000'),
);

fwrite(STDOUT, sprintf("Demo user created with ID %d.\n", $userId));

