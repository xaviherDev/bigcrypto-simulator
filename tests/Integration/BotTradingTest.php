<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Account\Application\UpdateTradingFees;
use App\Auth\Application\RegisterUser;
use App\Bot\Application\BotTradeService;
use App\Bot\Application\BotAlertService;
use App\Bot\Application\ConservativeBotEngine;
use App\Bot\Application\AiBotEngine;
use App\Bot\Application\CreateBot;
use App\Bot\Application\StopBot;
use App\Bot\Domain\BotException;
use App\Market\Domain\SupportedSymbol;
use App\Shared\Infrastructure\Database;
use PDO;
use PHPUnit\Framework\TestCase;
use Throwable;

final class BotTradingTest extends TestCase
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
            'Bot Trading',
            sprintf('bot-trade-%s@example.test', bin2hex(random_bytes(6))),
            'SecureBotTrade!2026',
            '10000',
        );
        (new UpdateTradingFees($this->pdo))->execute($this->userId, '1', '1');
    }

    protected function tearDown(): void
    {
        if (!$this->pdo instanceof PDO || $this->userId === null) {
            return;
        }

        $this->pdo->beginTransaction();

        try {
            $this->pdo->exec("DELETE FROM ai_analysis_cache WHERE provider = 'phpunit'");
            $this->pdo->exec("DELETE FROM ai_usage_daily WHERE usage_date = '2033-05-18'");
            foreach ([
                'transactions', 'orders', 'portfolio', 'bot_alerts', 'bot_logs',
                'bot_runtime_state', 'active_ai_slots', 'active_bot_slots', 'bot_config',
                'simulation_sessions',
            ] as $table) {
                $delete = $table === 'bot_runtime_state'
                    ? $this->pdo->prepare(
                        'DELETE r FROM bot_runtime_state r
                         INNER JOIN bot_config b ON b.id = r.bot_config_id
                         WHERE b.user_id = :user_id',
                    )
                    : $this->pdo->prepare(sprintf('DELETE FROM %s WHERE user_id = :user_id', $table));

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

    public function testBotBuysWithinTotalAllocationAndClosesItsFullPosition(): void
    {
        self::assertInstanceOf(PDO::class, $this->pdo);
        self::assertIsInt($this->userId);
        $botId = (new CreateBot($this->pdo))->conservative(
            $this->userId,
            SupportedSymbol::BTC,
            '1000',
            '100',
            'AUTO',
            'PRICE_THRESHOLD',
            ['interval' => '15m', 'price' => '100', 'direction' => 'ABOVE'],
            '5',
            '10',
        );
        $trading = new BotTradeService($this->pdo);

        $buyOrderId = $trading->buy($this->userId, $botId, '100', 'Señal de entrada de prueba.');
        $afterBuy = $this->botAndPosition($botId);
        self::assertGreaterThanOrEqual(0.0, (float) $afterBuy['cash_balance']);
        self::assertLessThan(0.01, (float) $afterBuy['cash_balance']);
        self::assertGreaterThan(9.9, (float) $afterBuy['quantity_available']);
        self::assertGreaterThan(100.0, (float) $afterBuy['average_price']);

        $sellOrderId = $trading->sell($this->userId, $botId, '110', 'Take Profit de prueba.');
        $afterSell = $this->botAndPosition($botId);
        self::assertGreaterThan(1070.0, (float) $afterSell['cash_balance']);
        self::assertSame('0.000000000000', $afterSell['quantity_available']);
        self::assertSame('0.00000000', $afterSell['average_price']);
        self::assertGreaterThan(70.0, (float) $afterSell['realized_pnl']);
        self::assertGreaterThan($buyOrderId, $sellOrderId);

        $history = $this->pdo->prepare(
            "SELECT COUNT(*) FROM transactions
             WHERE user_id = :user_id AND bot_config_id = :bot_id AND source = 'CONSERVATIVE_BOT'",
        );
        $history->execute(['user_id' => $this->userId, 'bot_id' => $botId]);
        self::assertSame(2, (int) $history->fetchColumn());
    }

    public function testBotCannotSellWithoutAnOpenPosition(): void
    {
        self::assertInstanceOf(PDO::class, $this->pdo);
        self::assertIsInt($this->userId);
        $botId = (new CreateBot($this->pdo))->ai(
            $this->userId,
            SupportedSymbol::ETH,
            '1000',
            '25',
            'AUTO',
            '7',
        );

        $this->expectException(BotException::class);
        $this->expectExceptionMessage('El bot no tiene una posición que vender.');
        (new BotTradeService($this->pdo))->sell($this->userId, $botId, '2000', 'SELL sin posición.');
    }

    public function testAllowsOnlyOnePendingAlertPerBot(): void
    {
        self::assertInstanceOf(PDO::class, $this->pdo);
        self::assertIsInt($this->userId);
        $botId = (new CreateBot($this->pdo))->conservative(
            $this->userId,
            SupportedSymbol::SOL,
            '1000',
            '25',
            'ALERT',
            'SMA_CROSS',
            ['interval' => '15m', 'fast_period' => '9', 'slow_period' => '21'],
            '5',
            '10',
        );
        $alerts = new BotAlertService($this->pdo);

        $firstId = $alerts->create($botId, $this->userId, 'SOLUSDT', 'BUY', '100', 'Cruce alcista.');
        $duplicate = $alerts->create($botId, $this->userId, 'SOLUSDT', 'SELL', '99', 'Cruce bajista.');
        self::assertIsInt($firstId);
        self::assertNull($duplicate);

        $alerts->reject($this->userId, $firstId);
        $nextId = $alerts->create($botId, $this->userId, 'SOLUSDT', 'BUY', '101', 'Nueva señal.');
        self::assertIsInt($nextId);
        self::assertGreaterThan($firstId, $nextId);
        $orderId = $alerts->accept($this->userId, $nextId, '101', new BotTradeService($this->pdo));
        self::assertGreaterThan(0, $orderId);

        $statement = $this->pdo->prepare(
            "SELECT status, COUNT(*) AS total FROM bot_alerts
             WHERE bot_config_id = :bot_id GROUP BY status ORDER BY status",
        );
        $statement->execute(['bot_id' => $botId]);
        self::assertSame(
            [['status' => 'ACCEPTED', 'total' => 1], ['status' => 'REJECTED', 'total' => 1]],
            $statement->fetchAll(),
        );
    }

    public function testStopsBotLiquidatesPositionReturnsBudgetAndReleasesSlots(): void
    {
        self::assertInstanceOf(PDO::class, $this->pdo);
        self::assertIsInt($this->userId);
        $botId = (new CreateBot($this->pdo))->ai(
            $this->userId,
            SupportedSymbol::BTC,
            '1000',
            '100',
            'AUTO',
            '7',
        );
        (new BotTradeService($this->pdo))->buy($this->userId, $botId, '100', 'Entrada previa a detención.');

        $returned = (new StopBot($this->pdo))->execute($this->userId, $botId, '110');
        self::assertGreaterThan(1070.0, (float) $returned);

        $bot = $this->pdo->prepare('SELECT status, cash_balance, stopped_at FROM bot_config WHERE id = :bot_id');
        $bot->execute(['bot_id' => $botId]);
        $storedBot = $bot->fetch();
        self::assertIsArray($storedBot);
        self::assertSame('STOPPED', $storedBot['status']);
        self::assertSame('0.00000000', $storedBot['cash_balance']);
        self::assertNotNull($storedBot['stopped_at']);

        $user = $this->pdo->prepare('SELECT cash_balance FROM users WHERE id = :user_id');
        $user->execute(['user_id' => $this->userId]);
        self::assertGreaterThan(10070.0, (float) $user->fetchColumn());

        $slots = $this->pdo->prepare(
            'SELECT
                (SELECT COUNT(*) FROM active_bot_slots WHERE bot_config_id = :symbol_bot_id) +
                (SELECT COUNT(*) FROM active_ai_slots WHERE bot_config_id = :ai_bot_id)',
        );
        $slots->execute(['symbol_bot_id' => $botId, 'ai_bot_id' => $botId]);
        self::assertSame(0, (int) $slots->fetchColumn());

        $sell = $this->pdo->prepare(
            "SELECT COUNT(*) FROM transactions
             WHERE bot_config_id = :bot_id AND side = 'SELL' AND source = 'AI_BOT'",
        );
        $sell->execute(['bot_id' => $botId]);
        self::assertSame(1, (int) $sell->fetchColumn());
    }

    public function testConservativeEngineProcessesNewCandleOnceAndAlwaysAppliesRiskExit(): void
    {
        self::assertInstanceOf(PDO::class, $this->pdo);
        self::assertIsInt($this->userId);
        $botId = (new CreateBot($this->pdo))->conservative(
            $this->userId,
            SupportedSymbol::BTC,
            '1000',
            '100',
            'AUTO',
            'PRICE_THRESHOLD',
            ['interval' => '1m', 'price' => '100', 'direction' => 'ABOVE'],
            '5',
            '10',
        );
        $engine = new ConservativeBotEngine(
            $this->pdo,
            new BotTradeService($this->pdo),
            new BotAlertService($this->pdo),
        );
        $candles = static fn (): array => [
            ['time' => 1, 'open' => 99.0, 'high' => 100.0, 'low' => 98.0, 'close' => 99.0, 'volume' => 1.0],
            ['time' => 2, 'open' => 99.0, 'high' => 102.0, 'low' => 99.0, 'close' => 101.0, 'volume' => 1.0],
            ['time' => 3, 'open' => 101.0, 'high' => 103.0, 'low' => 100.0, 'close' => 102.0, 'volume' => 1.0],
        ];

        $entry = $engine->run(['BTCUSDT' => '101'], $candles);
        self::assertSame(1, $entry['trades']);
        self::assertSame([], $entry['errors']);

        $duplicate = $engine->run(['BTCUSDT' => '105'], $candles);
        self::assertSame(0, $duplicate['trades']);
        self::assertSame([], $duplicate['errors']);

        $takeProfit = $engine->run(['BTCUSDT' => '120'], $candles);
        self::assertSame(1, $takeProfit['trades']);
        self::assertSame([], $takeProfit['errors']);

        $position = $this->pdo->prepare(
            'SELECT quantity_available, average_price FROM portfolio WHERE bot_config_id = :bot_id',
        );
        $position->execute(['bot_id' => $botId]);
        self::assertSame(
            ['quantity_available' => '0.000000000000', 'average_price' => '0.00000000'],
            $position->fetch(),
        );
    }

    public function testAiEngineUsesStructuredAnalysisCacheAndProcessesWindowOnce(): void
    {
        self::assertInstanceOf(PDO::class, $this->pdo);
        self::assertIsInt($this->userId);
        $botId = (new CreateBot($this->pdo))->ai(
            $this->userId,
            SupportedSymbol::ETH,
            '1000',
            '25',
            'AUTO',
            '7',
        );
        $engine = new AiBotEngine(
            $this->pdo,
            new BotTradeService($this->pdo),
            new BotAlertService($this->pdo),
            provider: 'phpunit',
            model: 'fake-model',
            dailyLimit: 10,
        );
        $candlesLoader = static function (): array {
            return array_map(
                static fn (int $index): array => [
                    'time' => $index,
                    'open' => 100.0 + $index,
                    'high' => 102.0 + $index,
                    'low' => 99.0 + $index,
                    'close' => 101.0 + $index,
                    'volume' => 10.0,
                ],
                range(1, 32),
            );
        };
        $calls = 0;
        $analyzer = static function (array $context) use (&$calls): array {
            ++$calls;

            return [
                'analysis' => [
                    'decision' => 'BUY',
                    'confidence' => 8,
                    'risk' => 4,
                    'explanation' => 'Confirmación alcista multitemporal.',
                ],
                'raw' => ['test' => true, 'symbol' => $context['symbol']],
            ];
        };

        $first = $engine->run(['ETHUSDT' => '100'], $candlesLoader, $analyzer, 2_000_000_000);
        self::assertSame(1, $first['requests']);
        self::assertSame(1, $first['trades']);
        self::assertSame([], $first['errors']);
        self::assertSame(1, $calls);

        $second = $engine->run(['ETHUSDT' => '101'], $candlesLoader, $analyzer, 2_000_000_000);
        self::assertSame(0, $second['requests']);
        self::assertSame(0, $second['trades']);
        self::assertSame(1, $calls);

        $cache = $this->pdo->prepare(
            "SELECT status, decision, confidence, risk_level
             FROM ai_analysis_cache WHERE provider = 'phpunit' AND symbol = 'ETHUSDT'",
        );
        $cache->execute();
        self::assertSame(
            ['status' => 'SUCCESS', 'decision' => 'BUY', 'confidence' => 8, 'risk_level' => 4],
            $cache->fetch(),
        );

        $decisionLog = $this->pdo->prepare(
            "SELECT context FROM bot_logs
             WHERE bot_config_id = :bot_id AND event_type = 'AI_DECISION'
             ORDER BY id DESC LIMIT 1",
        );
        $decisionLog->execute(['bot_id' => $botId]);
        $decisionContext = json_decode((string) $decisionLog->fetchColumn(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('BUY', $decisionContext['decision']);
        self::assertSame(8, $decisionContext['confidence']);
        self::assertSame(4, $decisionContext['risk']);
        self::assertSame('TRADE_EXECUTED', $decisionContext['outcome']);
        self::assertIsInt($decisionContext['order_id']);
        self::assertNull($decisionContext['alert_id']);

        $position = $this->pdo->prepare(
            'SELECT quantity_available FROM portfolio WHERE bot_config_id = :bot_id',
        );
        $position->execute(['bot_id' => $botId]);
        self::assertGreaterThan(0.0, (float) $position->fetchColumn());
    }

    /** @return array<string, mixed> */
    private function botAndPosition(int $botId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT b.cash_balance, p.quantity_available, p.average_price, p.realized_pnl
             FROM bot_config b
             INNER JOIN portfolio p ON p.bot_config_id = b.id
             WHERE b.id = :bot_id',
        );
        $statement->execute(['bot_id' => $botId]);
        $row = $statement->fetch();
        self::assertIsArray($row);

        return $row;
    }
}
