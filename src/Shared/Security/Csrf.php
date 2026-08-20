<?php

declare(strict_types=1);

namespace App\Shared\Security;

final class Csrf
{
    private const SESSION_KEY = '_csrf_token';

    public static function token(): string
    {
        if (!isset($_SESSION[self::SESSION_KEY])) {
            $_SESSION[self::SESSION_KEY] = bin2hex(random_bytes(32));
        }

        return (string) $_SESSION[self::SESSION_KEY];
    }

    public static function verify(?string $submittedToken): bool
    {
        $knownToken = $_SESSION[self::SESSION_KEY] ?? null;

        return is_string($knownToken)
            && is_string($submittedToken)
            && hash_equals($knownToken, $submittedToken);
    }

    public static function rotate(): string
    {
        unset($_SESSION[self::SESSION_KEY]);

        return self::token();
    }
}

