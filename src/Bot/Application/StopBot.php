<?php

declare(strict_types=1);

namespace App\Bot\Application;

use App\Bot\Domain\BotException;
use App\Market\Domain\SupportedSymbol;
use App\Trading\Domain\CommissionCalculator;
use PDO;
use Throwable;

final class StopBot
{
    private const MONEY_SCALE = 8;
    private const QUANTITY_SCALE = 12;

    public function __construct(
        private readonly PDO $pdo,
        private readonly CommissionCalculator $commissions = new CommissionCalculator(),
    ) {
    }

    public function symbol(int $userId, int $botId): SupportedSymbol
    {
        $statement = $this->pdo->prepare(
            "SELECT symbol FROM bot_config
             WHERE id = :bot_id AND user_id = :user_id AND status = 'ACTIVE'",
        );
        $statement->execute(['bot_id' => $botId, 'user_id' => $userId]);
        $symbol = $statement->fetchColumn();

        if (!is_string($symbol)) {
            throw new BotException('El bot no está activo.');
        }

        return SupportedSymbol::fromInput($symbol);
    }

    public function execute(int $userId, int $botId, string $marketPrice): string
    {
        if (!is_numeric($marketPrice) || bccomp($marketPrice, '0', self::MONEY_SCALE) <= 0) {
            throw new BotException('El precio de liquidación no es válido.');
        }

        $marketPrice = bcadd($marketPrice, '0', self::MONEY_SCALE);
        $this->pdo->beginTransaction();

        try {
            $statement = $this->pdo->prepare(
                "SELECT b.*, u.sell_fee_percent
                 FROM bot_config b
                 INNER JOIN users u ON u.id = b.user_id AND u.status = 'ACTIVE'
                 INNER JOIN simulation_sessions s ON s.id = b.session_id AND s.status = 'ACTIVE'
                 WHERE b.id = :bot_id AND b.user_id = :user_id AND b.status = 'ACTIVE'
                 FOR UPDATE",
            );
            $statement->execute(['bot_id' => $botId, 'user_id' => $userId]);
            $bot = $statement->fetch();

            if (!is_array($bot)) {
                throw new BotException('El bot no está activo.');
            }

            $positionStatement = $this->pdo->prepare(
                'SELECT * FROM portfolio WHERE bot_config_id = :bot_id FOR UPDATE',
            );
            $positionStatement->execute(['bot_id' => $botId]);
            $position = $positionStatement->fetch();
            $quantity = is_array($position)
                ? bcadd((string) $position['quantity_available'], (string) $position['quantity_reserved'], self::QUANTITY_SCALE)
                : '0.000000000000';

            $reservedStatement = $this->pdo->prepare(
                "SELECT COALESCE(SUM(reserved_quote), 0)
                 FROM orders WHERE bot_config_id = :bot_id AND status = 'PENDING'",
            );
            $reservedStatement->execute(['bot_id' => $botId]);
            $releasedQuote = bcadd((string) $reservedStatement->fetchColumn(), '0', self::MONEY_SCALE);

            $cancelOrders = $this->pdo->prepare(
                "UPDATE orders
                 SET status = 'CANCELLED', reserved_quote = 0, reserved_quantity = 0,
                     error_message = 'Cancelada por detención del bot'
                 WHERE bot_config_id = :bot_id AND status = 'PENDING'",
            );
            $cancelOrders->execute(['bot_id' => $botId]);
            $expireAlerts = $this->pdo->prepare(
                "UPDATE bot_alerts
                 SET status = 'EXPIRED', responded_at = UTC_TIMESTAMP()
                 WHERE bot_config_id = :bot_id AND status = 'PENDING'",
            );
            $expireAlerts->execute(['bot_id' => $botId]);

            $liquidationNet = '0.00000000';

            if (bccomp($quantity, '0', self::QUANTITY_SCALE) > 0) {
                if (!is_array($position)) {
                    throw new BotException('No se pudo bloquear la posición del bot.');
                }

                $gross = bcmul($quantity, $marketPrice, self::MONEY_SCALE);
                $income = $this->commissions->sell($gross, (string) $bot['sell_fee_percent']);
                $costBasis = bcmul($quantity, (string) $position['average_price'], self::MONEY_SCALE);
                $realizedPnl = bcsub($income['net'], $costBasis, self::MONEY_SCALE);
                $liquidationNet = $income['net'];

                $updatePosition = $this->pdo->prepare(
                    'UPDATE portfolio
                     SET quantity_available = 0, quantity_reserved = 0, average_price = 0,
                         realized_pnl = realized_pnl + :realized_pnl
                     WHERE id = :position_id',
                );
                $updatePosition->execute(['realized_pnl' => $realizedPnl, 'position_id' => $position['id']]);
                $this->recordLiquidation($bot, $marketPrice, $quantity, $income, $realizedPnl);
            }

            $returned = bcadd(
                bcadd((string) $bot['cash_balance'], $releasedQuote, self::MONEY_SCALE),
                $liquidationNet,
                self::MONEY_SCALE,
            );
            $creditUser = $this->pdo->prepare(
                'UPDATE users SET cash_balance = cash_balance + :returned WHERE id = :user_id',
            );
            $creditUser->execute(['returned' => $returned, 'user_id' => $userId]);
            $stopBot = $this->pdo->prepare(
                "UPDATE bot_config
                 SET cash_balance = 0, status = 'STOPPED', stopped_at = UTC_TIMESTAMP()
                 WHERE id = :bot_id",
            );
            $stopBot->execute(['bot_id' => $botId]);

            $deleteAiSlot = $this->pdo->prepare('DELETE FROM active_ai_slots WHERE bot_config_id = :bot_id');
            $deleteAiSlot->execute(['bot_id' => $botId]);
            $deleteSymbolSlot = $this->pdo->prepare('DELETE FROM active_bot_slots WHERE bot_config_id = :bot_id');
            $deleteSymbolSlot->execute(['bot_id' => $botId]);

            $log = $this->pdo->prepare(
                "INSERT INTO bot_logs (bot_config_id, user_id, level, event_type, message, context)
                 VALUES (:bot_id, :user_id, 'INFO', 'BOT_STOPPED',
                         'Bot detenido manualmente y presupuesto devuelto.', :context)",
            );
            $log->execute([
                'bot_id' => $botId,
                'user_id' => $userId,
                'context' => json_encode(['returned' => $returned, 'liquidation_price' => $marketPrice], JSON_THROW_ON_ERROR),
            ]);

            $this->pdo->commit();

            return $returned;
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $error;
        }
    }

    /** @param array<string, mixed> $bot @param array{gross: string, fee: string, net: string} $income */
    private function recordLiquidation(
        array $bot,
        string $price,
        string $quantity,
        array $income,
        string $realizedPnl,
    ): void {
        $source = $bot['type'] === 'AI' ? 'AI_BOT' : 'CONSERVATIVE_BOT';
        $order = $this->pdo->prepare(
            "INSERT INTO orders (
                user_id, session_id, bot_config_id, symbol, source, side, type, status,
                requested_quantity, fee_percent, executed_price, executed_quantity, executed_at
             ) VALUES (
                :user_id, :session_id, :bot_id, :symbol, :source, 'SELL', 'MARKET', 'EXECUTED',
                :requested_quantity, :fee_percent, :executed_price, :executed_quantity, UTC_TIMESTAMP()
             )",
        );
        $order->execute([
            'user_id' => $bot['user_id'],
            'session_id' => $bot['session_id'],
            'bot_id' => $bot['id'],
            'symbol' => $bot['symbol'],
            'source' => $source,
            'requested_quantity' => $quantity,
            'fee_percent' => $bot['sell_fee_percent'],
            'executed_price' => $price,
            'executed_quantity' => $quantity,
        ]);
        $orderId = (int) $this->pdo->lastInsertId();
        $transaction = $this->pdo->prepare(
            "INSERT INTO transactions (
                user_id, session_id, order_id, bot_config_id, symbol, source, side,
                price, quantity, gross_amount, fee_amount, net_amount, realized_pnl
             ) VALUES (
                :user_id, :session_id, :order_id, :bot_id, :symbol, :source, 'SELL',
                :price, :quantity, :gross, :fee, :net, :realized_pnl
             )",
        );
        $transaction->execute([
            'user_id' => $bot['user_id'],
            'session_id' => $bot['session_id'],
            'order_id' => $orderId,
            'bot_id' => $bot['id'],
            'symbol' => $bot['symbol'],
            'source' => $source,
            'price' => $price,
            'quantity' => $quantity,
            'gross' => $income['gross'],
            'fee' => $income['fee'],
            'net' => $income['net'],
            'realized_pnl' => $realizedPnl,
        ]);
    }
}
