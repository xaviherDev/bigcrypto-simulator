<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure;

use App\Shared\Config\Env;
use PDO;

final class Database
{
    private static ?PDO $connection = null;

    private function __construct()
    {
    }

    public static function connection(): PDO
    {
        if (self::$connection instanceof PDO) {
            return self::$connection;
        }

        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            Env::string('DB_HOST', '127.0.0.1'),
            Env::int('DB_PORT', 3306),
            Env::string('DB_DATABASE'),
        );

        self::$connection = new PDO(
            $dsn,
            Env::string('DB_USERNAME'),
            Env::string('DB_PASSWORD'),
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_STRINGIFY_FETCHES => false,
            ],
        );

        return self::$connection;
    }

    public static function resetForTests(): void
    {
        self::$connection = null;
    }
}

