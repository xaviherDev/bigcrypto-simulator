<?php

declare(strict_types=1);

namespace App\Bot\Application;

use App\Bot\Domain\BotException;
use App\Market\Domain\SupportedSymbol;
use JsonException;
use PDO;
use PDOException;
use Throwable;

final class CreateBot
{
    private const INTERVALS = ['1m', '5m', '15m', '1h'];
    private const MODES = ['AUTO', 'ALERT'];

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function ai(
        int $userId,
        SupportedSymbol $symbol,
        string $budget,
        string $positionPercent,
        string $mode,
        string $confidenceThreshold,
    ): int {
        $budget = $this->decimal($budget, 'El presupuesto', '100', null, 8);
        $positionPercent = $this->decimal($positionPercent, 'El porcentaje por operación', '10', '100', 2);
        $mode = $this->mode($mode);
        $confidence = filter_var($confidenceThreshold, FILTER_VALIDATE_INT);

        if ($confidence === false || $confidence < 1 || $confidence > 10) {
            throw new BotException('La confianza mínima debe estar entre 1 y 10.');
        }

        return $this->create(
            $userId,
            $symbol,
            'AI',
            sprintf('Bot IA %s', str_replace('USDT', '', $symbol->value)),
            $budget,
            $positionPercent,
            $mode,
            null,
            null,
            null,
            null,
            $confidence,
        );
    }

    /** @param array<string, string> $parameters */
    public function conservative(
        int $userId,
        SupportedSymbol $symbol,
        string $budget,
        string $positionPercent,
        string $mode,
        string $ruleType,
        array $parameters,
        string $stopLoss,
        string $takeProfit,
        bool $exitOnOppositeSignal = true,
    ): int {
        $budget = $this->decimal($budget, 'El presupuesto', '100', null, 8);
        $positionPercent = $this->decimal($positionPercent, 'El porcentaje por operación', '10', '100', 2);
        $mode = $this->mode($mode);
        $ruleType = strtoupper(trim($ruleType));
        $ruleParameters = $this->ruleParameters($ruleType, $parameters);
        $stopLoss = $this->decimal($stopLoss, 'El Stop Loss', '0.1', '50', 2);
        $takeProfit = $this->decimal($takeProfit, 'El Take Profit', '0.1', '100', 2);

        return $this->create(
            $userId,
            $symbol,
            'CONSERVATIVE',
            sprintf('Bot Conservador %s', str_replace('USDT', '', $symbol->value)),
            $budget,
            $positionPercent,
            $mode,
            $ruleType,
            $ruleParameters,
            $stopLoss,
            $takeProfit,
            null,
            $exitOnOppositeSignal,
        );
    }

    private function create(
        int $userId,
        SupportedSymbol $symbol,
        string $type,
        string $name,
        string $budget,
        string $positionPercent,
        string $mode,
        ?string $ruleType,
        ?string $ruleParameters,
        ?string $stopLoss,
        ?string $takeProfit,
        ?int $confidence,
        bool $exitOnOppositeSignal = true,
    ): int {
        $this->pdo->beginTransaction();

        try {
            $accountStatement = $this->pdo->prepare(
                "SELECT u.cash_balance, s.id AS session_id
                 FROM users u
                 INNER JOIN simulation_sessions s ON s.user_id = u.id AND s.status = 'ACTIVE'
                 WHERE u.id = :user_id AND u.status = 'ACTIVE'
                 FOR UPDATE",
            );
            $accountStatement->execute(['user_id' => $userId]);
            $account = $accountStatement->fetch();

            if (!is_array($account)) {
                throw new BotException('No se encontró una cuenta activa.');
            }

            $oppositeType = $this->pdo->prepare(
                "SELECT type FROM bot_config
                 WHERE user_id = :user_id AND session_id = :session_id
                   AND status = 'ACTIVE' AND type <> :type
                 LIMIT 1",
            );
            $oppositeType->execute([
                'user_id' => $userId,
                'session_id' => $account['session_id'],
                'type' => $type,
            ]);

            if ($oppositeType->fetchColumn() !== false) {
                throw new BotException(
                    'El Bot IA y el Bot Conservador no pueden estar activos al mismo tiempo. Detén el bot activo antes de cambiar de tipo.',
                );
            }

            if (bccomp($budget, (string) $account['cash_balance'], 8) > 0) {
                throw new BotException('El presupuesto no puede superar el efectivo disponible.');
            }

            $insert = $this->pdo->prepare(
                'INSERT INTO bot_config (
                    user_id, session_id, type, symbol, name, budget_initial, cash_balance,
                    position_percent, operation_mode, rule_type, rule_parameters,
                    stop_loss_percent, take_profit_percent, confidence_threshold,
                    exit_on_opposite_signal
                 ) VALUES (
                    :user_id, :session_id, :type, :symbol, :name, :budget_initial, :cash_balance,
                    :position_percent, :operation_mode, :rule_type, :rule_parameters,
                    :stop_loss_percent, :take_profit_percent, :confidence_threshold,
                    :exit_on_opposite_signal
                 )',
            );
            $insert->execute([
                'user_id' => $userId,
                'session_id' => $account['session_id'],
                'type' => $type,
                'symbol' => $symbol->value,
                'name' => $name,
                'budget_initial' => $budget,
                'cash_balance' => $budget,
                'position_percent' => $positionPercent,
                'operation_mode' => $mode,
                'rule_type' => $ruleType,
                'rule_parameters' => $ruleParameters,
                'stop_loss_percent' => $stopLoss,
                'take_profit_percent' => $takeProfit,
                'confidence_threshold' => $confidence,
                'exit_on_opposite_signal' => $exitOnOppositeSignal ? 1 : 0,
            ]);
            $botId = (int) $this->pdo->lastInsertId();

            $slot = $this->pdo->prepare(
                'INSERT INTO active_bot_slots (user_id, symbol, bot_config_id)
                 VALUES (:user_id, :symbol, :bot_id)',
            );
            $slot->execute(['user_id' => $userId, 'symbol' => $symbol->value, 'bot_id' => $botId]);

            if ($type === 'AI') {
                $aiSlot = $this->pdo->prepare(
                    'INSERT INTO active_ai_slots (user_id, bot_config_id) VALUES (:user_id, :bot_id)',
                );
                $aiSlot->execute(['user_id' => $userId, 'bot_id' => $botId]);
            }

            $runtimeState = $this->pdo->prepare(
                'INSERT INTO bot_runtime_state (bot_config_id) VALUES (:bot_id)',
            );
            $runtimeState->execute(['bot_id' => $botId]);

            $deduct = $this->pdo->prepare(
                'UPDATE users SET cash_balance = cash_balance - :budget WHERE id = :user_id',
            );
            $deduct->execute(['budget' => $budget, 'user_id' => $userId]);
            $this->pdo->commit();

            return $botId;
        } catch (PDOException $error) {
            $this->rollBack();

            if ((int) ($error->errorInfo[1] ?? 0) === 1062) {
                if ($type === 'AI') {
                    throw new BotException('Solo se permite un Bot IA activo y un bot por criptoactivo.');
                }

                throw new BotException('Ya existe un bot activo para este criptoactivo.');
            }

            throw $error;
        } catch (Throwable $error) {
            $this->rollBack();
            throw $error;
        }
    }

    /** @param array<string, string> $parameters */
    private function ruleParameters(string $ruleType, array $parameters): string
    {
        $interval = trim($parameters['interval'] ?? '');

        if (!in_array($interval, self::INTERVALS, true)) {
            throw new BotException('La temporalidad seleccionada no es válida.');
        }

        $validated = ['interval' => $interval];

        if ($ruleType === 'PRICE_THRESHOLD') {
            $validated['price'] = $this->decimal($parameters['price'] ?? '', 'El precio umbral', '0.00000001', null, 8);
            $direction = strtoupper(trim($parameters['direction'] ?? ''));

            if (!in_array($direction, ['ABOVE', 'BELOW'], true)) {
                throw new BotException('La dirección del umbral no es válida.');
            }

            $validated['direction'] = $direction;
        } elseif ($ruleType === 'SMA_CROSS') {
            $fast = $this->integer($parameters['fast_period'] ?? '', 'La SMA rápida', 2, 199);
            $slow = $this->integer($parameters['slow_period'] ?? '', 'La SMA lenta', 3, 200);

            if ($fast >= $slow) {
                throw new BotException('La SMA rápida debe ser menor que la SMA lenta.');
            }

            $validated['fast_period'] = $fast;
            $validated['slow_period'] = $slow;
        } elseif ($ruleType === 'SUPPORT_RESISTANCE') {
            $validated['lookback'] = $this->integer($parameters['lookback'] ?? '', 'La ventana', 5, 200);
            $direction = strtoupper(trim($parameters['direction'] ?? ''));

            if (!in_array($direction, ['BREAKOUT', 'BREAKDOWN'], true)) {
                throw new BotException('La dirección de ruptura no es válida.');
            }

            $validated['direction'] = $direction;
        } else {
            throw new BotException('La regla conservadora seleccionada no es válida.');
        }

        try {
            return json_encode($validated, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new BotException('No se pudieron guardar los parámetros del bot.', previous: $error);
        }
    }

    private function mode(string $mode): string
    {
        $mode = strtoupper(trim($mode));

        if (!in_array($mode, self::MODES, true)) {
            throw new BotException('El modo de operación no es válido.');
        }

        return $mode;
    }

    private function decimal(string $value, string $label, string $minimum, ?string $maximum, int $scale): string
    {
        $value = trim(str_replace(',', '.', $value));

        if (!preg_match('/^\d+(?:\.\d+)?$/', $value)) {
            throw new BotException(sprintf('%s no es válido.', $label));
        }

        if (bccomp($value, $minimum, $scale) < 0 || ($maximum !== null && bccomp($value, $maximum, $scale) > 0)) {
            $range = $maximum === null ? sprintf('como mínimo %s', $minimum) : sprintf('entre %s y %s', $minimum, $maximum);
            throw new BotException(sprintf('%s debe ser %s.', $label, $range));
        }

        return bcadd($value, '0', $scale);
    }

    private function integer(string $value, string $label, int $minimum, int $maximum): int
    {
        $integer = filter_var($value, FILTER_VALIDATE_INT);

        if ($integer === false || $integer < $minimum || $integer > $maximum) {
            throw new BotException(sprintf('%s debe estar entre %d y %d.', $label, $minimum, $maximum));
        }

        return $integer;
    }

    private function rollBack(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }
}
