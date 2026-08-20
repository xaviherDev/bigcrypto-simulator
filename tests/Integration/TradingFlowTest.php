<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Auth\Application\RegisterUser;
use App\Market\Domain\SupportedSymbol;
use App\Shared\Infrastructure\Database;
use App\Trading\Application\OrderMatchingEngine;
use App\Trading\Application\TradeService;
use PDO;
use PHPUnit\Framework\TestCase;
use Throwable;

final class TradingFlowTest extends TestCase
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

        $email = sprintf('trading-%s@example.test', bin2hex(random_bytes(6)));
        $this->userId = (new RegisterUser($this->pdo))->execute(
            'Trading Integration',
            $email,
            'SecureTrading!2026',
            '10000',
        );
    }

    protected function tearDown(): void
    {
        if (!$this->pdo instanceof PDO || $this->userId === null) {
            return;
        }

        $this->pdo->beginTransaction();

        try {
            foreach (['transactions', 'orders', 'portfolio'] as $table) {
                $delete = $this->pdo->prepare(sprintf('DELETE FROM %s WHERE user_id = :user_id', $table));
                $delete->execute(['user_id' => $this->userId]);
            }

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

    public function testMarketTradingReservationsCancellationAndMatching(): void
    {
        self::assertInstanceOf(PDO::class, $this->pdo);
        self::assertIsInt($this->userId);
        $trades = new TradeService($this->pdo);

        $trades->marketBuy($this->userId, SupportedSymbol::BTC, '1000', '100');
        self::assertSame('9000.00000000', $this->cashBalance());
        self::assertSame(['10.000000000000', '0.000000000000'], $this->positionQuantities());

        $sellOrderId = $trades->placePendingSell(
            $this->userId,
            SupportedSymbol::BTC,
            '2',
            '110',
            'LIMIT',
        );
        self::assertSame(['8.000000000000', '2.000000000000'], $this->positionQuantities());
        $trades->cancelPending($this->userId, $sellOrderId);
        self::assertSame(['10.000000000000', '0.000000000000'], $this->positionQuantities());

        $buyOrderId = $trades->placeLimitBuy($this->userId, SupportedSymbol::BTC, '500', '90');
        self::assertSame('8500.00000000', $this->cashBalance());
        $result = (new OrderMatchingEngine($this->pdo, $trades))->run(['BTCUSDT' => '80']);

        self::assertSame(1, $result['executed']);
        self::assertSame('8500.00000000', $this->cashBalance());
        self::assertSame(['16.250000000000', '0.000000000000'], $this->positionQuantities());

        $order = $this->pdo->prepare('SELECT status, reserved_quote FROM orders WHERE id = :id');
        $order->execute(['id' => $buyOrderId]);
        self::assertSame(['status' => 'EXECUTED', 'reserved_quote' => '0.00000000'], $order->fetch());
    }

    private function cashBalance(): string
    {
        $statement = $this->pdo->prepare('SELECT cash_balance FROM users WHERE id = :id');
        $statement->execute(['id' => $this->userId]);

        return (string) $statement->fetchColumn();
    }

    /** @return array{string, string} */
    private function positionQuantities(): array
    {
        $statement = $this->pdo->prepare(
            "SELECT quantity_available, quantity_reserved
             FROM portfolio WHERE user_id = :user_id AND symbol = 'BTCUSDT' AND owner_key = 'manual'",
        );
        $statement->execute(['user_id' => $this->userId]);
        $position = $statement->fetch();

        self::assertIsArray($position);

        return [(string) $position['quantity_available'], (string) $position['quantity_reserved']];
    }
}

