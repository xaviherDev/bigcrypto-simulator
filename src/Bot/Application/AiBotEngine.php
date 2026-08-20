<?php

declare(strict_types=1);

namespace App\Bot\Application;

use App\Bot\Domain\BotException;
use App\Market\Domain\CandleInterval;
use App\Market\Domain\SupportedSymbol;
use JsonException;
use PDO;
use Throwable;

final class AiBotEngine
{
    private const QUANTITY_SCALE = 12;

    public function __construct(
        private readonly PDO $pdo,
        private readonly BotTradeService $trades,
        private readonly BotAlertService $alerts,
        private readonly AiMarketContextBuilder $contextBuilder = new AiMarketContextBuilder(),
        private readonly string $provider = 'gemini',
        private readonly string $model = 'gemini-3.5-flash-lite',
        private readonly int $dailyLimit = 600,
    ) {
    }

    /**
     * @param array<string, string> $prices
     * @param callable(SupportedSymbol, CandleInterval, int): list<array{time: int, open: float, high: float, low: float, close: float, volume: float}> $candlesLoader
     * @param callable(array<string, mixed>): array{analysis: array{decision: string, confidence: int, risk: int, explanation: string}, raw: array<string, mixed>} $analyzer
     * @return array{checked: int, trades: int, alerts: int, requests: int, errors: list<string>}
     */
    public function run(array $prices, callable $candlesLoader, callable $analyzer, ?int $now = null): array
    {
        $now ??= time();
        $windowEpoch = (int) (floor($now / 900) * 900);
        $windowStart = gmdate('Y-m-d H:i:s', $windowEpoch);
        $usageDate = gmdate('Y-m-d', $now);
        $result = ['checked' => 0, 'trades' => 0, 'alerts' => 0, 'requests' => 0, 'errors' => []];

        foreach ($this->activeBots() as $bot) {
            ++$result['checked'];

            try {
                if ((int) ($bot['last_closed_candle_time'] ?? 0) >= $windowEpoch) {
                    continue;
                }

                $price = $prices[(string) $bot['symbol']] ?? null;

                if (!is_string($price) || !is_numeric($price)) {
                    throw new BotException('No hay un precio actual válido para el Bot IA.');
                }

                $analysis = $this->cachedAnalysis((string) $bot['symbol'], $windowStart);

                if ($analysis === null) {
                    if (!$this->claimQuota($usageDate)) {
                        $analysis = $this->fallback('QUOTA_BLOCKED', 'Límite diario interno de IA alcanzado.');
                        $this->storeAnalysis((string) $bot['symbol'], $windowStart, $analysis, null, null);
                    } else {
                        ++$result['requests'];

                        try {
                            $context = $this->marketContext((string) $bot['symbol'], $candlesLoader);
                            $response = $analyzer($context);
                            $analysis = [
                                'status' => 'SUCCESS',
                                ...$response['analysis'],
                            ];
                            $this->storeAnalysis((string) $bot['symbol'], $windowStart, $analysis, $context, $response['raw']);
                        } catch (Throwable $error) {
                            $analysis = $this->fallback('FAILED', $error->getMessage());
                            $this->storeAnalysis((string) $bot['symbol'], $windowStart, $analysis, null, null);
                            $result['errors'][] = sprintf('Bot IA #%d: %s', (int) $bot['id'], $error->getMessage());
                        }
                    }
                }

                $this->dispatch($bot, $analysis, $price, $windowEpoch, $result);
            } catch (Throwable $error) {
                $message = sprintf('Bot IA #%d: %s', (int) $bot['id'], $error->getMessage());
                $result['errors'][] = $message;
                $this->log((int) $bot['id'], (int) $bot['user_id'], 'ERROR', 'AI_EVALUATION_ERROR', $message, null);
            }
        }

        return $result;
    }

    /** @return list<array<string, mixed>> */
    private function activeBots(): array
    {
        $statement = $this->pdo->query(
            "SELECT b.*, r.last_closed_candle_time,
                    COALESCE(p.quantity_available + p.quantity_reserved, 0) AS position_quantity
             FROM bot_config b
             INNER JOIN simulation_sessions s ON s.id = b.session_id AND s.status = 'ACTIVE'
             INNER JOIN bot_runtime_state r ON r.bot_config_id = b.id
             LEFT JOIN portfolio p ON p.bot_config_id = b.id
             WHERE b.type = 'AI' AND b.status = 'ACTIVE'
             ORDER BY b.id",
        );

        return $statement->fetchAll();
    }

    /**
     * @param callable(SupportedSymbol, CandleInterval, int): array $candlesLoader
     * @return array<string, mixed>
     */
    private function marketContext(string $symbol, callable $candlesLoader): array
    {
        $supportedSymbol = SupportedSymbol::fromInput($symbol);
        $candles = [];

        foreach (CandleInterval::cases() as $interval) {
            $series = $candlesLoader($supportedSymbol, $interval, 32);

            if ($series !== []) {
                array_pop($series);
            }

            $candles[$interval->value] = $series;
        }

        return $this->contextBuilder->build($symbol, $candles);
    }

    /** @return null|array{status: string, decision: string, confidence: int, risk: int, explanation: string} */
    private function cachedAnalysis(string $symbol, string $windowStart): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT status, decision, confidence, risk_level AS risk, explanation
             FROM ai_analysis_cache
             WHERE symbol = :symbol AND interval_start = :interval_start
               AND provider = :provider AND model = :model
             LIMIT 1',
        );
        $statement->execute([
            'symbol' => $symbol,
            'interval_start' => $windowStart,
            'provider' => $this->provider,
            'model' => $this->model,
        ]);
        $analysis = $statement->fetch();

        if (!is_array($analysis)) {
            return null;
        }

        return [
            'status' => (string) $analysis['status'],
            'decision' => (string) $analysis['decision'],
            'confidence' => (int) $analysis['confidence'],
            'risk' => (int) $analysis['risk'],
            'explanation' => (string) $analysis['explanation'],
        ];
    }

    private function claimQuota(string $usageDate): bool
    {
        $this->pdo->beginTransaction();

        try {
            $insert = $this->pdo->prepare(
                'INSERT INTO ai_usage_daily (usage_date, request_count) VALUES (:usage_date, 0)
                 ON DUPLICATE KEY UPDATE usage_date = VALUES(usage_date)',
            );
            $insert->execute(['usage_date' => $usageDate]);
            $lock = $this->pdo->prepare(
                'SELECT request_count FROM ai_usage_daily WHERE usage_date = :usage_date FOR UPDATE',
            );
            $lock->execute(['usage_date' => $usageDate]);
            $count = (int) $lock->fetchColumn();

            if ($count >= $this->dailyLimit) {
                $this->pdo->commit();

                return false;
            }

            $increment = $this->pdo->prepare(
                'UPDATE ai_usage_daily SET request_count = request_count + 1 WHERE usage_date = :usage_date',
            );
            $increment->execute(['usage_date' => $usageDate]);
            $this->pdo->commit();

            return true;
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $error;
        }
    }

    /**
     * @param array{status: string, decision: string, confidence: int, risk: int, explanation: string} $analysis
     * @param null|array<string, mixed> $request
     * @param null|array<string, mixed> $response
     */
    private function storeAnalysis(string $symbol, string $windowStart, array $analysis, ?array $request, ?array $response): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO ai_analysis_cache (
                symbol, interval_start, provider, model, status, decision, confidence,
                risk_level, explanation, request_payload, response_payload
             ) VALUES (
                :symbol, :interval_start, :provider, :model, :status, :decision, :confidence,
                :risk, :explanation, :request_payload, :response_payload
             )',
        );
        $statement->execute([
            'symbol' => $symbol,
            'interval_start' => $windowStart,
            'provider' => $this->provider,
            'model' => $this->model,
            'status' => $analysis['status'],
            'decision' => $analysis['decision'],
            'confidence' => $analysis['confidence'],
            'risk' => $analysis['risk'],
            'explanation' => mb_substr($analysis['explanation'], 0, 1000),
            'request_payload' => $request === null ? null : json_encode($request, JSON_THROW_ON_ERROR),
            'response_payload' => $response === null ? null : json_encode($response, JSON_THROW_ON_ERROR),
        ]);
    }

    /**
     * @param array<string, mixed> $bot
     * @param array{status: string, decision: string, confidence: int, risk: int, explanation: string} $analysis
     * @param array{checked: int, trades: int, alerts: int, requests: int, errors: list<string>} $result
     */
    private function dispatch(array $bot, array $analysis, string $price, int $windowEpoch, array &$result): void
    {
        $decision = $analysis['decision'];
        $hasPosition = bccomp((string) $bot['position_quantity'], '0', self::QUANTITY_SCALE) > 0;
        $eligible = $analysis['status'] === 'SUCCESS'
            && $analysis['confidence'] >= (int) $bot['confidence_threshold'];
        $reason = sprintf(
            'IA %s · confianza %d/10 · riesgo %d/10: %s',
            $decision,
            $analysis['confidence'],
            $analysis['risk'],
            $analysis['explanation'],
        );

        $outcome = 'HOLD';
        $orderId = null;
        $alertId = null;

        if ($eligible && (($decision === 'BUY' && !$hasPosition) || ($decision === 'SELL' && $hasPosition))) {
            if ($bot['operation_mode'] === 'AUTO') {
                $orderId = $decision === 'BUY'
                    ? $this->trades->buy((int) $bot['user_id'], (int) $bot['id'], $price, $reason)
                    : $this->trades->sell((int) $bot['user_id'], (int) $bot['id'], $price, $reason);
                $outcome = 'TRADE_EXECUTED';
                ++$result['trades'];
            } else {
                $alertId = $this->alerts->create(
                    (int) $bot['id'],
                    (int) $bot['user_id'],
                    (string) $bot['symbol'],
                    $decision,
                    $price,
                    $reason,
                );

                if ($alertId !== null) {
                    $outcome = 'ALERT_CREATED';
                    ++$result['alerts'];
                } else {
                    $outcome = 'ALERT_ALREADY_PENDING';
                }
            }
        } else {
            $outcome = match (true) {
                $analysis['status'] !== 'SUCCESS' => $analysis['status'],
                !$eligible => 'LOW_CONFIDENCE',
                $decision === 'SELL' && !$hasPosition => 'NO_POSITION',
                $decision === 'BUY' && $hasPosition => 'POSITION_ALREADY_OPEN',
                default => 'HOLD',
            };
        }

        $this->log(
            (int) $bot['id'],
            (int) $bot['user_id'],
            $analysis['status'] === 'SUCCESS' ? 'INFO' : 'WARNING',
            'AI_DECISION',
            $reason,
            [
                ...$analysis,
                'outcome' => $outcome,
                'operation_mode' => (string) $bot['operation_mode'],
                'confidence_threshold' => (int) $bot['confidence_threshold'],
                'eligible' => $eligible,
                'had_position' => $hasPosition,
                'price' => $price,
                'order_id' => $orderId,
                'alert_id' => $alertId,
                'window_epoch' => $windowEpoch,
            ],
        );

        $state = $this->pdo->prepare(
            'UPDATE bot_runtime_state
             SET last_closed_candle_time = :closed_window_epoch,
                 last_signal_candle_time = :signal_window_epoch,
                 last_signal_type = :signal_type
             WHERE bot_config_id = :bot_id',
        );
        $storedSignal = ($decision === 'SELL' && !$hasPosition) || !$eligible ? 'HOLD' : $decision;
        $state->execute([
            'closed_window_epoch' => $windowEpoch,
            'signal_window_epoch' => $windowEpoch,
            'signal_type' => $storedSignal,
            'bot_id' => $bot['id'],
        ]);
        $touch = $this->pdo->prepare('UPDATE bot_config SET last_evaluated_at = UTC_TIMESTAMP() WHERE id = :bot_id');
        $touch->execute(['bot_id' => $bot['id']]);
    }

    /** @return array{status: string, decision: string, confidence: int, risk: int, explanation: string} */
    private function fallback(string $status, string $message): array
    {
        return [
            'status' => $status,
            'decision' => 'HOLD',
            'confidence' => 1,
            'risk' => 10,
            'explanation' => mb_substr($message, 0, 1000),
        ];
    }

    /** @param null|array<string, mixed> $context */
    private function log(int $botId, int $userId, string $level, string $eventType, string $message, ?array $context): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO bot_logs (bot_config_id, user_id, level, event_type, message, context)
             VALUES (:bot_id, :user_id, :level, :event_type, :message, :context)',
        );
        $statement->execute([
            'bot_id' => $botId,
            'user_id' => $userId,
            'level' => $level,
            'event_type' => $eventType,
            'message' => mb_substr($message, 0, 1000),
            'context' => $context === null ? null : json_encode($context, JSON_THROW_ON_ERROR),
        ]);
    }
}
