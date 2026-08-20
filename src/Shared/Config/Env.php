<?php

declare(strict_types=1);

namespace App\Shared\Config;

use RuntimeException;

final class Env
{
    public static function string(string $key, ?string $default = null): string
    {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? $default;

        if ($value === null || $value === '') {
            throw new RuntimeException(sprintf('Missing required environment variable: %s', $key));
        }

        return (string) $value;
    }

    public static function int(string $key, int $default): int
    {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? $default;

        if (filter_var($value, FILTER_VALIDATE_INT) === false) {
            throw new RuntimeException(sprintf('Environment variable %s must be an integer.', $key));
        }

        return (int) $value;
    }

    public static function bool(string $key, bool $default): bool
    {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? $default;

        if (is_bool($value)) {
            return $value;
        }

        $parsed = filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);

        if ($parsed === null) {
            throw new RuntimeException(sprintf('Environment variable %s must be boolean.', $key));
        }

        return $parsed;
    }
}

