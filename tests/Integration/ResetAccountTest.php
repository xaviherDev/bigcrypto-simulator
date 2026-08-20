<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Account\Application\ResetAccount;
use App\Account\Domain\AccountException;
use App\Auth\Application\RegisterUser;
use App\Market\Domain\SupportedSymbol;
use App\Shared\Infrastructure\Database;
use App\Trading\Application\TradeService;
use PDO;
use PHPUnit\Framework\TestCase;
use Throwable;

final class ResetAccountTest extends TestCase
{
    private ?PDO $pdo = null;
    private ?int $userId = null;

    protected function setUp(): void
    {
        try {
            $this->pdo = Database::connection();
        } catch (Throwable $error) {
            self::markTestSkipped('MySQL integration database is unavailable: ' . $error->getMessage());
        }

        $this->userId = (new RegisterUser($this->pdo))->execute(
            'Reset Integration',
            sprintf('reset-%s@example.test', bin2hex(random_bytes(6))),
            'SecureReset!2026',
            '12000',
        );
    }

    protected function tearDown(): void
    {
        if (!$this->pdo instanceof PDO || $this->userId === null) {
            return;
        }

        $this->pdo->beginTransaction();

        try {
            foreach (['transactions', 'orders', 'portfolio', 'simulation_sessions'] as $table) {
                $delete = $this->pdo->prepare(sprintf('DELETE FROM %s WHERE user_id = :user_id', $table));
                $delete->execute(['user_id' => $this->userId]);
            }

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

    public function testArchivesCurrentSimulationAndCreatesCleanSession(): void
    {
        self::assertInstanceOf(PDO::class, $this->pdo);
        self::assertIsInt($this->userId);

        $trades = new TradeService($this->pdo);
        $trades->marketBuy($this->userId, SupportedSymbol::BTC, '1000', '100');
        $pendingOrderId = $trades->placeLimitBuy($this->userId, SupportedSymbol::ETH, '500', '80');

        $newSessionId = (new ResetAccount($this->pdo))->execute($this->userId, ' REINICIAR ');

        $account = $this->pdo->prepare(
            "SELECT u.cash_balance, s.id AS session_id, s.sequence_number, s.status
             FROM users u
             INNER JOIN simulation_sessions s ON s.user_id = u.id AND s.status = 'ACTIVE'
             WHERE u.id = :user_id",
        );
        $account->execute(['user_id' => $this->userId]);
        self::assertSame([
            'cash_balance' => '12000.00000000',
            'session_id' => $newSessionId,
            'sequence_number' => 2,
            'status' => 'ACTIVE',
        ], $account->fetch());

        $archived = $this->pdo->prepare(
            "SELECT status, ended_at, reset_reason
             FROM simulation_sessions WHERE user_id = :user_id AND sequence_number = 1",
        );
        $archived->execute(['user_id' => $this->userId]);
        $oldSession = $archived->fetch();
        self::assertIsArray($oldSession);
        self::assertSame('ARCHIVED', $oldSession['status']);
        self::assertNotNull($oldSession['ended_at']);
        self::assertSame('Reinicio solicitado por el usuario', $oldSession['reset_reason']);

        $order = $this->pdo->prepare('SELECT status, reserved_quote FROM orders WHERE id = :id');
        $order->execute(['id' => $pendingOrderId]);
        self::assertSame(
            ['status' => 'CANCELLED', 'reserved_quote' => '0.00000000'],
            $order->fetch(),
        );

        $position = $this->pdo->prepare(
            "SELECT quantity_available, quantity_reserved
             FROM portfolio WHERE user_id = :user_id AND symbol = 'BTCUSDT'",
        );
        $position->execute(['user_id' => $this->userId]);
        self::assertSame(
            ['quantity_available' => '0.000000000000', 'quantity_reserved' => '0.000000000000'],
            $position->fetch(),
        );

        $history = $this->pdo->prepare(
            "SELECT COUNT(*) FROM transactions t
             INNER JOIN simulation_sessions s ON s.id = t.session_id
             WHERE t.user_id = :user_id AND s.status = 'ARCHIVED'",
        );
        $history->execute(['user_id' => $this->userId]);
        self::assertSame(1, (int) $history->fetchColumn());
    }

    public function testRejectsAnIncorrectConfirmationWithoutChangingTheSession(): void
    {
        self::assertInstanceOf(PDO::class, $this->pdo);
        self::assertIsInt($this->userId);

        try {
            (new ResetAccount($this->pdo))->execute($this->userId, 'confirmar');
            self::fail('The reset confirmation should have been rejected.');
        } catch (AccountException $error) {
            self::assertSame('Escribe REINICIAR para confirmar el reinicio de la cuenta.', $error->getMessage());
        }

        $activeSessions = $this->pdo->prepare(
            "SELECT COUNT(*) FROM simulation_sessions
             WHERE user_id = :user_id AND status = 'ACTIVE' AND sequence_number = 1",
        );
        $activeSessions->execute(['user_id' => $this->userId]);
        self::assertSame(1, (int) $activeSessions->fetchColumn());
    }
}
