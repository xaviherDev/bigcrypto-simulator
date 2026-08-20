<?php

declare(strict_types=1);

namespace App\Auth\Infrastructure;

final class AuthSession
{
    private const USER_ID_KEY = 'authenticated_user_id';

    public function login(int $userId): void
    {
        session_regenerate_id(true);
        $_SESSION[self::USER_ID_KEY] = $userId;
    }

    public function logout(): void
    {
        $_SESSION = [];

        if (ini_get('session.use_cookies')) {
            $parameters = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $parameters['path'],
                'domain' => $parameters['domain'],
                'secure' => $parameters['secure'],
                'httponly' => $parameters['httponly'],
                'samesite' => $parameters['samesite'] ?? 'Strict',
            ]);
        }

        session_destroy();
    }

    public function userId(): ?int
    {
        $userId = $_SESSION[self::USER_ID_KEY] ?? null;

        return is_int($userId) ? $userId : null;
    }

    public function check(): bool
    {
        return $this->userId() !== null;
    }
}

