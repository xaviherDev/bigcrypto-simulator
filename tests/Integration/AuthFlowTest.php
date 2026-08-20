<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Auth\Application\AuthenticateUser;
use App\Auth\Application\RegisterUser;
use App\Auth\Domain\AuthException;
use App\Auth\Infrastructure\LoginRateLimiter;
use App\Shared\Infrastructure\Database;
use PDO;
use PHPUnit\Framework\TestCase;
use Throwable;

final class AuthFlowTest extends TestCase
{
    private ?PDO $pdo = null;
    private ?int $userId = null;
    private string $email;

    protected function setUp(): void
    {
        $this->email = sprintf('integration-%s@example.test', bin2hex(random_bytes(6)));

        try {
            $this->pdo = Database::connection();
        } catch (Throwable $error) {
            self::markTestSkipped('MySQL integration database is unavailable: ' . $error->getMessage());
        }
    }

    protected function tearDown(): void
    {
        if (!$this->pdo instanceof PDO || $this->userId === null) {
            return;
        }

        $this->pdo->beginTransaction();

        try {
            $emailHash = hash('sha256', $this->email);
            $deleteAttempts = $this->pdo->prepare('DELETE FROM login_attempts WHERE email_hash = :email_hash');
            $deleteAttempts->execute(['email_hash' => $emailHash]);

            $deleteSessions = $this->pdo->prepare('DELETE FROM simulation_sessions WHERE user_id = :user_id');
            $deleteSessions->execute(['user_id' => $this->userId]);

            $deleteUser = $this->pdo->prepare('DELETE FROM users WHERE id = :user_id');
            $deleteUser->execute(['user_id' => $this->userId]);

            $this->pdo->exec(
                "UPDATE system_counters
                 SET counter_value = GREATEST(counter_value - 1, 0)
                 WHERE counter_key = 'registered_users'",
            );
            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $error;
        }
    }

    public function testRegistersAndAuthenticatesAUser(): void
    {
        self::assertInstanceOf(PDO::class, $this->pdo);
        $password = 'SecureDemo!2026';
        $this->userId = (new RegisterUser($this->pdo))->execute(
            'Integration User',
            $this->email,
            $password,
            '12500.50',
        );

        $account = $this->pdo->prepare(
            "SELECT u.password_hash, u.cash_balance, s.status
             FROM users u
             INNER JOIN simulation_sessions s ON s.user_id = u.id
             WHERE u.id = :id",
        );
        $account->execute(['id' => $this->userId]);
        $stored = $account->fetch();

        self::assertIsArray($stored);
        self::assertTrue(password_verify($password, (string) $stored['password_hash']));
        self::assertSame('12500.50000000', $stored['cash_balance']);
        self::assertSame('ACTIVE', $stored['status']);

        $authenticated = (new AuthenticateUser($this->pdo, new LoginRateLimiter($this->pdo)))->execute(
            $this->email,
            $password,
            '127.0.0.200',
        );

        self::assertSame($this->userId, $authenticated['id']);
        self::assertSame($this->email, $authenticated['email']);
    }

    public function testRejectsRegistrationWhenFiveUsersAreAlreadyRegistered(): void
    {
        self::assertInstanceOf(PDO::class, $this->pdo);
        $originalLimit = $_ENV['MAX_REGISTERED_USERS'] ?? null;
        $originalCount = (int) $this->pdo->query(
            "SELECT counter_value FROM system_counters WHERE counter_key = 'registered_users'",
        )->fetchColumn();
        $this->pdo->exec(
            "UPDATE system_counters SET counter_value = 5 WHERE counter_key = 'registered_users'",
        );
        $_ENV['MAX_REGISTERED_USERS'] = '5';
        $unexpectedUserId = null;
        $caught = null;

        try {
            $unexpectedUserId = (new RegisterUser($this->pdo))->execute(
                'Sixth User',
                $this->email,
                'SecureDemo!2026',
                '10000',
            );
        } catch (AuthException $error) {
            $caught = $error;
        } finally {
            if (is_int($unexpectedUserId)) {
                $this->pdo->prepare('DELETE FROM simulation_sessions WHERE user_id = :user_id')
                    ->execute(['user_id' => $unexpectedUserId]);
                $this->pdo->prepare('DELETE FROM users WHERE id = :user_id')
                    ->execute(['user_id' => $unexpectedUserId]);
            }

            $restore = $this->pdo->prepare(
                "UPDATE system_counters SET counter_value = :count WHERE counter_key = 'registered_users'",
            );
            $restore->execute(['count' => $originalCount]);

            if ($originalLimit === null) {
                unset($_ENV['MAX_REGISTERED_USERS']);
            } else {
                $_ENV['MAX_REGISTERED_USERS'] = $originalLimit;
            }
        }

        self::assertInstanceOf(AuthException::class, $caught);
        self::assertSame('El límite de usuarios de demostración ha sido alcanzado.', $caught->getMessage());
    }
}
