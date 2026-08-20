<?php

declare(strict_types=1);

namespace App\Bot\Application;

use App\Bot\Domain\BotException;
use PDO;
use PDOException;
use Throwable;

final class BotAlertService
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function create(
        int $botId,
        int $userId,
        string $symbol,
        string $signalType,
        string $triggerPrice,
        string $message,
    ): ?int {
        $signalType = strtoupper(trim($signalType));

        if (!in_array($signalType, ['BUY', 'SELL'], true)) {
            throw new BotException('El tipo de alerta no es válido.');
        }

        if (!is_numeric($triggerPrice) || bccomp($triggerPrice, '0', 8) <= 0) {
            throw new BotException('El precio de la alerta no es válido.');
        }

        $message = trim($message);

        if ($message === '' || mb_strlen($message) > 500) {
            throw new BotException('El mensaje de la alerta no es válido.');
        }

        $this->expirePending($botId);

        try {
            $statement = $this->pdo->prepare(
                "INSERT INTO bot_alerts (
                    bot_config_id, user_id, symbol, signal_type, trigger_price,
                    message, expires_at
                 )
                 SELECT b.id, b.user_id, b.symbol, :signal_type, :trigger_price,
                        :message, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 15 MINUTE)
                 FROM bot_config b
                 INNER JOIN simulation_sessions s ON s.id = b.session_id AND s.status = 'ACTIVE'
                 WHERE b.id = :bot_id AND b.user_id = :user_id AND b.status = 'ACTIVE'",
            );
            $statement->execute([
                'signal_type' => $signalType,
                'trigger_price' => bcadd($triggerPrice, '0', 8),
                'message' => $message,
                'bot_id' => $botId,
                'user_id' => $userId,
            ]);

            if ($statement->rowCount() !== 1) {
                throw new BotException('No se pudo asociar la alerta a un bot activo.');
            }

            return (int) $this->pdo->lastInsertId();
        } catch (PDOException $error) {
            if ((int) ($error->errorInfo[1] ?? 0) === 1062) {
                return null;
            }

            throw $error;
        }
    }

    public function reject(int $userId, int $alertId): void
    {
        $statement = $this->pdo->prepare(
            "UPDATE bot_alerts
             SET status = 'REJECTED', responded_at = UTC_TIMESTAMP()
             WHERE id = :alert_id AND user_id = :user_id AND status = 'PENDING'
               AND expires_at > UTC_TIMESTAMP()",
        );
        $statement->execute(['alert_id' => $alertId, 'user_id' => $userId]);

        if ($statement->rowCount() !== 1) {
            throw new BotException('La alerta ya no está disponible.');
        }
    }

    /** @return array<string, mixed> */
    public function details(int $userId, int $alertId): array
    {
        $statement = $this->pdo->prepare(
            "SELECT a.id, a.bot_config_id, a.signal_type, a.message, a.expires_at,
                    b.symbol, b.status AS bot_status,
                    COALESCE(p.quantity_available + p.quantity_reserved, 0) AS position_quantity
             FROM bot_alerts a
             INNER JOIN bot_config b ON b.id = a.bot_config_id AND b.user_id = a.user_id
             INNER JOIN simulation_sessions s ON s.id = b.session_id AND s.status = 'ACTIVE'
             LEFT JOIN portfolio p ON p.bot_config_id = b.id
             WHERE a.id = :alert_id AND a.user_id = :user_id AND a.status = 'PENDING'
               AND a.expires_at > UTC_TIMESTAMP()
             LIMIT 1",
        );
        $statement->execute(['alert_id' => $alertId, 'user_id' => $userId]);
        $alert = $statement->fetch();

        if (!is_array($alert) || $alert['bot_status'] !== 'ACTIVE') {
            throw new BotException('La alerta ya no está disponible.');
        }

        return $alert;
    }

    public function accept(int $userId, int $alertId, string $marketPrice, BotTradeService $trades): int
    {
        $alert = $this->details($userId, $alertId);
        $hasPosition = bccomp((string) $alert['position_quantity'], '0', 12) > 0;

        if (($alert['signal_type'] === 'BUY' && $hasPosition) || ($alert['signal_type'] === 'SELL' && !$hasPosition)) {
            $this->expireAsInvalid($userId, $alertId);
            throw new BotException('La situación del bot ha cambiado y la alerta ya no es válida.');
        }

        $accept = $this->pdo->prepare(
            "UPDATE bot_alerts
             SET status = 'ACCEPTED', responded_at = UTC_TIMESTAMP()
             WHERE id = :alert_id AND user_id = :user_id AND status = 'PENDING'
               AND expires_at > UTC_TIMESTAMP()",
        );
        $accept->execute(['alert_id' => $alertId, 'user_id' => $userId]);

        if ($accept->rowCount() !== 1) {
            throw new BotException('La alerta ya no está disponible.');
        }

        try {
            return $alert['signal_type'] === 'BUY'
                ? $trades->buy($userId, (int) $alert['bot_config_id'], $marketPrice, (string) $alert['message'])
                : $trades->sell($userId, (int) $alert['bot_config_id'], $marketPrice, (string) $alert['message']);
        } catch (Throwable $error) {
            $restore = $this->pdo->prepare(
                "UPDATE bot_alerts SET status = 'PENDING', responded_at = NULL
                 WHERE id = :alert_id AND user_id = :user_id AND status = 'ACCEPTED'
                   AND expires_at > UTC_TIMESTAMP()",
            );
            $restore->execute(['alert_id' => $alertId, 'user_id' => $userId]);
            throw $error;
        }
    }

    public function expireAll(): int
    {
        $statement = $this->pdo->prepare(
            "UPDATE bot_alerts
             SET status = 'EXPIRED', responded_at = UTC_TIMESTAMP()
             WHERE status = 'PENDING' AND expires_at <= UTC_TIMESTAMP()",
        );
        $statement->execute();

        return $statement->rowCount();
    }

    private function expirePending(int $botId): void
    {
        $statement = $this->pdo->prepare(
            "UPDATE bot_alerts
             SET status = 'EXPIRED', responded_at = UTC_TIMESTAMP()
             WHERE bot_config_id = :bot_id AND status = 'PENDING'
               AND expires_at <= UTC_TIMESTAMP()",
        );
        $statement->execute(['bot_id' => $botId]);
    }

    private function expireAsInvalid(int $userId, int $alertId): void
    {
        $statement = $this->pdo->prepare(
            "UPDATE bot_alerts
             SET status = 'EXPIRED', responded_at = UTC_TIMESTAMP()
             WHERE id = :alert_id AND user_id = :user_id AND status = 'PENDING'",
        );
        $statement->execute(['alert_id' => $alertId, 'user_id' => $userId]);
    }
}
