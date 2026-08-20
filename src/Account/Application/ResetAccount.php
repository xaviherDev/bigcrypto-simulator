<?php

declare(strict_types=1);

namespace App\Account\Application;

use App\Account\Domain\AccountException;
use PDO;
use Throwable;

final class ResetAccount
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function execute(int $userId, string $confirmation): int
    {
        if (mb_strtoupper(trim($confirmation), 'UTF-8') !== 'REINICIAR') {
            throw new AccountException('Escribe REINICIAR para confirmar el reinicio de la cuenta.');
        }

        $this->pdo->beginTransaction();

        try {
            $accountStatement = $this->pdo->prepare(
                "SELECT u.initial_balance, s.id AS session_id, s.sequence_number
                 FROM users u
                 INNER JOIN simulation_sessions s ON s.user_id = u.id AND s.status = 'ACTIVE'
                 WHERE u.id = :user_id AND u.status = 'ACTIVE'
                 FOR UPDATE",
            );
            $accountStatement->execute(['user_id' => $userId]);
            $account = $accountStatement->fetch();

            if (!is_array($account)) {
                throw new AccountException('No se encontró una simulación activa para reiniciar.');
            }

            $sessionId = (int) $account['session_id'];

            $expireAlerts = $this->pdo->prepare(
                "UPDATE bot_alerts a
                 INNER JOIN bot_config b ON b.id = a.bot_config_id
                 SET a.status = 'EXPIRED', a.responded_at = CURRENT_TIMESTAMP
                 WHERE b.session_id = :session_id AND a.status = 'PENDING'",
            );
            $expireAlerts->execute(['session_id' => $sessionId]);

            $deleteAiSlot = $this->pdo->prepare(
                'DELETE a FROM active_ai_slots a
                 INNER JOIN bot_config b ON b.id = a.bot_config_id
                 WHERE b.session_id = :session_id',
            );
            $deleteAiSlot->execute(['session_id' => $sessionId]);

            $deleteBotSlots = $this->pdo->prepare(
                'DELETE a FROM active_bot_slots a
                 INNER JOIN bot_config b ON b.id = a.bot_config_id
                 WHERE b.session_id = :session_id',
            );
            $deleteBotSlots->execute(['session_id' => $sessionId]);

            $stopBots = $this->pdo->prepare(
                "UPDATE bot_config
                 SET status = 'STOPPED', cash_balance = 0, stopped_at = CURRENT_TIMESTAMP
                 WHERE session_id = :session_id AND status IN ('ACTIVE', 'STOPPING')",
            );
            $stopBots->execute(['session_id' => $sessionId]);

            $cancelOrders = $this->pdo->prepare(
                "UPDATE orders
                 SET status = 'CANCELLED', reserved_quote = 0, reserved_quantity = 0,
                     error_message = 'Cancelada por reinicio de cuenta'
                 WHERE session_id = :session_id AND status = 'PENDING'",
            );
            $cancelOrders->execute(['session_id' => $sessionId]);

            $closePositions = $this->pdo->prepare(
                'UPDATE portfolio
                 SET quantity_available = 0, quantity_reserved = 0
                 WHERE session_id = :session_id',
            );
            $closePositions->execute(['session_id' => $sessionId]);

            $archiveSession = $this->pdo->prepare(
                "UPDATE simulation_sessions
                 SET status = 'ARCHIVED', ended_at = CURRENT_TIMESTAMP,
                     reset_reason = 'Reinicio solicitado por el usuario'
                 WHERE id = :session_id AND status = 'ACTIVE'",
            );
            $archiveSession->execute(['session_id' => $sessionId]);

            $resetBalance = $this->pdo->prepare(
                'UPDATE users SET cash_balance = initial_balance WHERE id = :user_id',
            );
            $resetBalance->execute(['user_id' => $userId]);

            $newSession = $this->pdo->prepare(
                'INSERT INTO simulation_sessions (user_id, sequence_number, initial_balance)
                 VALUES (:user_id, :sequence_number, :initial_balance)',
            );
            $newSession->execute([
                'user_id' => $userId,
                'sequence_number' => ((int) $account['sequence_number']) + 1,
                'initial_balance' => (string) $account['initial_balance'],
            ]);

            $newSessionId = (int) $this->pdo->lastInsertId();
            $this->pdo->commit();

            return $newSessionId;
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $error;
        }
    }
}
