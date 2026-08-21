<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Auth\Application\RegisterUser;
use App\Bot\Application\CreateBot;
use App\Bot\Domain\BotException;
use App\Market\Domain\SupportedSymbol;
use App\Shared\Infrastructure\Database;
use PDO;
use PHPUnit\Framework\TestCase;
use Throwable;

final class BotCreationTest extends TestCase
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
            'Bot Integration',
            sprintf('bot-%s@example.test', bin2hex(random_bytes(6))),
            'SecureBots!2026',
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
            foreach (['bot_alerts', 'bot_logs', 'bot_runtime_state', 'active_ai_slots', 'active_bot_slots', 'bot_config'] as $table) {
                $delete = $table === 'bot_runtime_state'
                    ? $this->pdo->prepare(
                        'DELETE r FROM bot_runtime_state r
                         INNER JOIN bot_config b ON b.id = r.bot_config_id
                         WHERE b.user_id = :user_id',
                    )
                    : $this->pdo->prepare(sprintf('DELETE FROM %s WHERE user_id = :user_id', $table));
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

    public function testCreatesBotsReservesBudgetsAndEnforcesExclusiveSlots(): void
    {
        self::assertInstanceOf(PDO::class, $this->pdo);
        self::assertIsInt($this->userId);
        $creator = new CreateBot($this->pdo);

        $firstConservativeId = $creator->conservative(
            $this->userId,
            SupportedSymbol::BTC,
            '1000',
            '25',
            'ALERT',
            'PRICE_THRESHOLD',
            ['interval' => '5m', 'price' => '50000', 'direction' => 'BELOW'],
            '5',
            '10',
        );
        $conservativeId = $creator->conservative(
            $this->userId,
            SupportedSymbol::ETH,
            '500',
            '40',
            'AUTO',
            'SMA_CROSS',
            ['interval' => '15m', 'fast_period' => '9', 'slow_period' => '21'],
            '5',
            '10',
        );

        self::assertGreaterThan(0, $firstConservativeId);
        self::assertGreaterThan($firstConservativeId, $conservativeId);
        self::assertSame('8500.00000000', $this->cashBalance());

        $runtimeStates = $this->pdo->prepare(
            'SELECT COUNT(*) FROM bot_runtime_state r
             INNER JOIN bot_config b ON b.id = r.bot_config_id
             WHERE b.user_id = :user_id',
        );
        $runtimeStates->execute(['user_id' => $this->userId]);
        self::assertSame(2, (int) $runtimeStates->fetchColumn());

        $bots = $this->pdo->prepare(
            'SELECT type, symbol, budget_initial, position_percent, operation_mode,
                    rule_type, rule_parameters, stop_loss_percent, take_profit_percent,
                    confidence_threshold, exit_on_opposite_signal, status
             FROM bot_config WHERE user_id = :user_id ORDER BY id',
        );
        $bots->execute(['user_id' => $this->userId]);
        $stored = $bots->fetchAll();

        self::assertCount(2, $stored);
        self::assertSame('CONSERVATIVE', $stored[0]['type']);
        self::assertSame('PRICE_THRESHOLD', $stored[0]['rule_type']);
        self::assertSame('CONSERVATIVE', $stored[1]['type']);
        self::assertSame('SMA_CROSS', $stored[1]['rule_type']);
        self::assertSame(1, (int) $stored[1]['exit_on_opposite_signal']);
        self::assertSame(
            ['interval' => '15m', 'fast_period' => 9, 'slow_period' => 21],
            json_decode((string) $stored[1]['rule_parameters'], true, flags: JSON_THROW_ON_ERROR),
        );

        $aiId = $creator->ai($this->userId, SupportedSymbol::SOL, '100', '25', 'AUTO', '7');
        self::assertGreaterThan($conservativeId, $aiId);

        try {
            $creator->conservative(
                $this->userId,
                SupportedSymbol::BTC,
                '100',
                '25',
                'ALERT',
                'PRICE_THRESHOLD',
                ['interval' => '5m', 'price' => '50000', 'direction' => 'BELOW'],
                '5',
                '10',
            );
            self::fail('A second bot for BTC should be rejected.');
        } catch (BotException $error) {
            self::assertStringContainsString('Ya existe un bot activo', $error->getMessage());
        }

        self::assertSame('8400.00000000', $this->cashBalance());
    }

    public function testAiAndConservativeBotsCanCoexistOnDifferentSymbols(): void
    {
        self::assertInstanceOf(PDO::class, $this->pdo);
        self::assertIsInt($this->userId);
        $creator = new CreateBot($this->pdo);
        $aiId = $creator->ai($this->userId, SupportedSymbol::BTC, '1000', '25', 'ALERT', '7');
        self::assertGreaterThan(0, $aiId);

        $conservativeId = $creator->conservative(
            $this->userId,
            SupportedSymbol::ETH,
            '500',
            '40',
            'AUTO',
            'SMA_CROSS',
            ['interval' => '15m', 'fast_period' => '9', 'slow_period' => '21'],
            '5',
            '10',
        );
        self::assertGreaterThan($aiId, $conservativeId);

        try {
            $creator->conservative(
                $this->userId,
                SupportedSymbol::BTC,
                '100',
                '25',
                'ALERT',
                'PRICE_THRESHOLD',
                ['interval' => '5m', 'price' => '50000', 'direction' => 'BELOW'],
                '5',
                '10',
            );
            self::fail('A conservative bot should be rejected on the AI bot symbol.');
        } catch (BotException $error) {
            self::assertStringContainsString('Ya existe un bot activo', $error->getMessage());
        }

        try {
            $creator->ai($this->userId, SupportedSymbol::SOL, '100', '25', 'AUTO', '7');
            self::fail('A second active AI bot should be rejected.');
        } catch (BotException $error) {
            self::assertStringContainsString('Solo se permite un Bot IA', $error->getMessage());
        }

        self::assertSame('8500.00000000', $this->cashBalance());
    }

    public function testRejectsBudgetAboveAvailableCash(): void
    {
        self::assertInstanceOf(PDO::class, $this->pdo);
        self::assertIsInt($this->userId);

        $this->expectException(BotException::class);
        $this->expectExceptionMessage('El presupuesto no puede superar el efectivo disponible.');
        (new CreateBot($this->pdo))->ai(
            $this->userId,
            SupportedSymbol::BTC,
            '10001',
            '25',
            'AUTO',
            '7',
        );
    }

    private function cashBalance(): string
    {
        $statement = $this->pdo->prepare('SELECT cash_balance FROM users WHERE id = :id');
        $statement->execute(['id' => $this->userId]);

        return (string) $statement->fetchColumn();
    }
}
