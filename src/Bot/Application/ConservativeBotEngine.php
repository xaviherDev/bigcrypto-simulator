<?php

declare(strict_types=1);

namespace App\Bot\Application;

use App\Bot\Domain\BotException;
use App\Bot\Domain\TechnicalSignalEvaluator;
use App\Market\Domain\CandleInterval;
use App\Market\Domain\SupportedSymbol;
use JsonException;
use PDO;
use Throwable;

final class ConservativeBotEngine
{
    private const MONEY_SCALE = 8;
    private const QUANTITY_SCALE = 12;

    public function __construct(
        private readonly PDO $pdo,
        private readonly BotTradeService $trades,
        private readonly BotAlertService $alerts,
        private readonly TechnicalSignalEvaluator $signals = new TechnicalSignalEvaluator(),
    ) {
    }

    /**
     * @param array<string, string> $prices
     * @param callable(SupportedSymbol, CandleInterval, int): list<array{time: int, open: float, high: float, low: float, close: float, volume: float}> $candlesLoader
     * @return array{checked: int, trades: int, alerts: int, errors: list<string>}
     */
    public function run(array $prices, callable $candlesLoader): array
    {
        $this->alerts->expireAll();
        $bots = $this->activeBots();
        $result = ['checked' => 0, 'trades' => 0, 'alerts' => 0, 'errors' => []];

        foreach ($bots as $bot) {
            ++$result['checked'];

            try {
                $price = $prices[(string) $bot['symbol']] ?? null;

                if (!is_string($price) || !is_numeric($price)) {
                    throw new BotException('No hay un precio actual válido para el bot.');
                }

                if ($this->executeRiskExit($bot, $price)) {
                    ++$result['trades'];
                    $this->touchEvaluation((int) $bot['id']);
                    continue;
                }

                $parameters = $this->parameters((string) $bot['rule_parameters']);
                $interval = CandleInterval::fromInput((string) ($parameters['interval'] ?? ''));
                $limit = $this->candleLimit((string) $bot['rule_type'], $parameters);
                $candles = $candlesLoader(SupportedSymbol::fromInput((string) $bot['symbol']), $interval, $limit);

                if (count($candles) < 3) {
                    throw new BotException('No hay suficientes velas para evaluar el bot.');
                }

                array_pop($candles); // Binance incluye la vela que aún está formándose.
                $signal = $this->signals->evaluate((string) $bot['rule_type'], $parameters, $candles);
                $candleTime = $signal['candle_time'];

                if ((int) ($bot['last_closed_candle_time'] ?? 0) >= $candleTime) {
                    $this->touchEvaluation((int) $bot['id']);
                    continue;
                }

                $this->markEvaluated((int) $bot['id'], $candleTime);
                $hasPosition = bccomp((string) $bot['position_quantity'], '0', self::QUANTITY_SCALE) > 0;

                if ($hasPosition && $signal['opposite'] && (int) $bot['exit_on_opposite_signal'] === 1) {
                    $this->dispatch($bot, 'SELL', $price, $signal['reason'], $candleTime, $result);
                } elseif (!$hasPosition && $signal['entry']) {
                    $this->dispatch($bot, 'BUY', $price, $signal['reason'], $candleTime, $result);
                } elseif (!$hasPosition && $signal['opposite']) {
                    $this->logHold($bot, $price, $signal['reason'], $candleTime);
                }
            } catch (Throwable $error) {
                $message = sprintf('Bot #%d: %s', (int) $bot['id'], $error->getMessage());
                $result['errors'][] = $message;
                $this->logError((int) $bot['id'], (int) $bot['user_id'], $message);
            }
        }

        return $result;
    }

    /** @return list<array<string, mixed>> */
    private function activeBots(): array
    {
        $statement = $this->pdo->query(
            "SELECT b.*, r.last_closed_candle_time,
                    COALESCE(p.quantity_available + p.quantity_reserved, 0) AS position_quantity,
                    COALESCE(p.average_price, 0) AS average_price
             FROM bot_config b
             INNER JOIN simulation_sessions s ON s.id = b.session_id AND s.status = 'ACTIVE'
             INNER JOIN bot_runtime_state r ON r.bot_config_id = b.id
             LEFT JOIN portfolio p ON p.bot_config_id = b.id
             WHERE b.type = 'CONSERVATIVE' AND b.status = 'ACTIVE'
             ORDER BY b.id",
        );

        return $statement->fetchAll();
    }

    /** @param array<string, mixed> $bot */
    private function executeRiskExit(array $bot, string $price): bool
    {
        if (bccomp((string) $bot['position_quantity'], '0', self::QUANTITY_SCALE) <= 0) {
            return false;
        }

        $average = (string) $bot['average_price'];
        $stopFactor = bcsub('1', bcdiv((string) $bot['stop_loss_percent'], '100', 10), 10);
        $takeFactor = bcadd('1', bcdiv((string) $bot['take_profit_percent'], '100', 10), 10);
        $stopPrice = bcmul($average, $stopFactor, self::MONEY_SCALE);
        $takePrice = bcmul($average, $takeFactor, self::MONEY_SCALE);

        if (bccomp($price, $stopPrice, self::MONEY_SCALE) <= 0) {
            $this->trades->sell((int) $bot['user_id'], (int) $bot['id'], $price, 'Stop Loss automático.');

            return true;
        }

        if (bccomp($price, $takePrice, self::MONEY_SCALE) >= 0) {
            $this->trades->sell((int) $bot['user_id'], (int) $bot['id'], $price, 'Take Profit automático.');

            return true;
        }

        return false;
    }

    /**
     * @param array<string, mixed> $bot
     * @param array{checked: int, trades: int, alerts: int, errors: list<string>} $result
     */
    private function dispatch(array $bot, string $side, string $price, string $reason, int $candleTime, array &$result): void
    {
        if ($bot['operation_mode'] === 'AUTO') {
            if ($side === 'BUY') {
                $this->trades->buy((int) $bot['user_id'], (int) $bot['id'], $price, $reason);
            } else {
                $this->trades->sell((int) $bot['user_id'], (int) $bot['id'], $price, $reason);
            }

            ++$result['trades'];
        } else {
            $alertId = $this->alerts->create(
                (int) $bot['id'],
                (int) $bot['user_id'],
                (string) $bot['symbol'],
                $side,
                $price,
                $reason,
            );

            if ($alertId !== null) {
                ++$result['alerts'];
            }
        }

        $this->markSignal((int) $bot['id'], $candleTime, $side);
    }

    /** @return array<string, mixed> */
    private function parameters(string $json): array
    {
        try {
            $parameters = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new BotException('La configuración técnica del bot no contiene JSON válido.', previous: $error);
        }

        if (!is_array($parameters)) {
            throw new BotException('La configuración técnica del bot no es válida.');
        }

        return $parameters;
    }

    /** @param array<string, mixed> $parameters */
    private function candleLimit(string $ruleType, array $parameters): int
    {
        $required = match ($ruleType) {
            'SMA_CROSS' => (int) ($parameters['slow_period'] ?? 21) + 3,
            'SUPPORT_RESISTANCE' => (int) ($parameters['lookback'] ?? 20) + 4,
            default => 4,
        };

        return min(max($required, 4), 500);
    }

    private function touchEvaluation(int $botId): void
    {
        $statement = $this->pdo->prepare('UPDATE bot_config SET last_evaluated_at = UTC_TIMESTAMP() WHERE id = :bot_id');
        $statement->execute(['bot_id' => $botId]);
    }

    private function markEvaluated(int $botId, int $candleTime): void
    {
        $state = $this->pdo->prepare(
            'UPDATE bot_runtime_state SET last_closed_candle_time = :candle_time WHERE bot_config_id = :bot_id',
        );
        $state->execute(['candle_time' => $candleTime, 'bot_id' => $botId]);
        $this->touchEvaluation($botId);
    }

    private function markSignal(int $botId, int $candleTime, string $side): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE bot_runtime_state
             SET last_signal_candle_time = :candle_time, last_signal_type = :signal_type
             WHERE bot_config_id = :bot_id',
        );
        $statement->execute(['candle_time' => $candleTime, 'signal_type' => $side, 'bot_id' => $botId]);
    }

    /** @param array<string, mixed> $bot */
    private function logHold(array $bot, string $price, string $reason, int $candleTime): void
    {
        $statement = $this->pdo->prepare(
            "INSERT INTO bot_logs (bot_config_id, user_id, level, event_type, message, context)
             VALUES (:bot_id, :user_id, 'INFO', 'SIGNAL_HOLD_NO_POSITION', :message, :context)",
        );
        $statement->execute([
            'bot_id' => $bot['id'],
            'user_id' => $bot['user_id'],
            'message' => 'Señal SELL convertida en HOLD porque no existe una posición abierta.',
            'context' => json_encode(['price' => $price, 'reason' => $reason], JSON_THROW_ON_ERROR),
        ]);
        $this->markSignal((int) $bot['id'], $candleTime, 'HOLD');
    }

    private function logError(int $botId, int $userId, string $message): void
    {
        $statement = $this->pdo->prepare(
            "INSERT INTO bot_logs (bot_config_id, user_id, level, event_type, message)
             VALUES (:bot_id, :user_id, 'ERROR', 'EVALUATION_ERROR', :message)",
        );
        $statement->execute(['bot_id' => $botId, 'user_id' => $userId, 'message' => mb_substr($message, 0, 1000)]);
    }
}
