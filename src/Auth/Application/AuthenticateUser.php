<?php

declare(strict_types=1);

namespace App\Auth\Application;

use App\Auth\Domain\AuthException;
use App\Auth\Infrastructure\LoginRateLimiter;
use PDO;

final class AuthenticateUser
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly LoginRateLimiter $rateLimiter,
    ) {
    }

    /** @return array{id: int, name: string, email: string} */
    public function execute(string $email, string $password, string $ipAddress): array
    {
        $email = mb_strtolower(trim($email));
        $this->rateLimiter->assertAllowed($email, $ipAddress);

        $statement = $this->pdo->prepare(
            "SELECT id, name, email, password_hash
             FROM users
             WHERE email = :email AND status = 'ACTIVE'
             LIMIT 1",
        );
        $statement->execute(['email' => $email]);
        $user = $statement->fetch();
        $valid = is_array($user) && password_verify($password, (string) $user['password_hash']);

        $this->rateLimiter->record($email, $ipAddress, $valid);

        if (!$valid) {
            throw new AuthException('Correo electrónico o contraseña incorrectos.');
        }

        if (password_needs_rehash((string) $user['password_hash'], PASSWORD_BCRYPT)) {
            $rehash = $this->pdo->prepare('UPDATE users SET password_hash = :hash WHERE id = :id');
            $rehash->execute([
                'hash' => password_hash($password, PASSWORD_BCRYPT),
                'id' => $user['id'],
            ]);
        }

        $updateLogin = $this->pdo->prepare('UPDATE users SET last_login_at = UTC_TIMESTAMP() WHERE id = :id');
        $updateLogin->execute(['id' => $user['id']]);

        return [
            'id' => (int) $user['id'],
            'name' => (string) $user['name'],
            'email' => (string) $user['email'],
        ];
    }
}

