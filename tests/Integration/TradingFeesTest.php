<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Account\Application\UpdateTradingFees;
use App\Auth\Application\RegisterUser;
use App\Shared\Infrastructure\Database;
use App\Trading\Domain\TradingException;
use PDO;
use PHPUnit\Framework\TestCase;
use Throwable;

final class TradingFeesTest extends TestCase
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
            'Fee Integration',
            sprintf('fees-%s@example.test', bin2hex(random_bytes(6))),
            'SecureFees!2026',
            '10000',
        );
    }

    protected function tearDown(): void
    {
        if (!$this->pdo instanceof PDO || $this->userId === null) {
            return;
        }

        $deleteSessions = $this->pdo->prepare('DELETE FROM simulation_sessions WHERE user_id = :id');
        $deleteSessions->execute(['id' => $this->userId]);
        $deleteUser = $this->pdo->prepare('DELETE FROM users WHERE id = :id');
        $deleteUser->execute(['id' => $this->userId]);
        $this->pdo->exec(
            "UPDATE system_counters SET counter_value = GREATEST(counter_value - 1, 0)
             WHERE counter_key = 'registered_users'",
        );
    }

    public function testUpdatesIndependentTradingFees(): void
    {
        (new UpdateTradingFees($this->pdo))->execute($this->userId, '0,125', '0.250');
        $statement = $this->pdo->prepare('SELECT buy_fee_percent, sell_fee_percent FROM users WHERE id = :id');
        $statement->execute(['id' => $this->userId]);

        self::assertSame(
            ['buy_fee_percent' => '0.12500', 'sell_fee_percent' => '0.25000'],
            $statement->fetch(),
        );
    }

    public function testRejectsFeeAboveMaximum(): void
    {
        $this->expectException(TradingException::class);

        (new UpdateTradingFees($this->pdo))->execute($this->userId, '5.001', '0');
    }
}

