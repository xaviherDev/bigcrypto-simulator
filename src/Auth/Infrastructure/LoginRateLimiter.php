<?php

declare(strict_types=1);

namespace App\Auth\Infrastructure;

use App\Auth\Domain\AuthException;
use PDO;

final class LoginRateLimiter
{
    private const MAX_FAILURES = 5;
    private const WINDOW_MINUTES = 15;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function assertAllowed(string $email, string $ipAddress): void
    {
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*)
             FROM login_attempts
             WHERE succeeded = FALSE
               AND attempted_at >= (UTC_TIMESTAMP() - INTERVAL 15 MINUTE)
               AND (ip_hash = :ip_hash OR email_hash = :email_hash)',
        );
        $statement->execute([
            'ip_hash' => $this->hash($ipAddress),
            'email_hash' => $this->hash($this->normalizeEmail($email)),
        ]);

        if ((int) $statement->fetchColumn() >= self::MAX_FAILURES) {
            throw new AuthException(sprintf(
                'Demasiados intentos. Espera %d minutos antes de volver a intentarlo.',
                self::WINDOW_MINUTES,
            ));
        }
    }

    public function record(string $email, string $ipAddress, bool $succeeded): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO login_attempts (ip_hash, email_hash, succeeded)
             VALUES (:ip_hash, :email_hash, :succeeded)',
        );
        $statement->execute([
            'ip_hash' => $this->hash($ipAddress),
            'email_hash' => $this->hash($this->normalizeEmail($email)),
            'succeeded' => $succeeded ? 1 : 0,
        ]);
    }

    private function hash(string $value): string
    {
        return hash('sha256', $value);
    }

    private function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }
}

