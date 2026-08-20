<?php

declare(strict_types=1);

namespace App\Bot\Application;

use App\Bot\Domain\BotException;
use App\Trading\Domain\CommissionCalculator;
use PDO;
use Throwable;

final class BotTradeService
{
    private const MONEY_SCALE = 8;
    private const QUANTITY_SCALE = 12;

    public function __construct(
        private readonly PDO $pdo,
        private readonly CommissionCalculator $commissions = new CommissionCalculator(),
    ) {
    }

    public function buy(int $userId, int $botId, string $marketPrice, string $reason): int
    {
        $marketPrice = $this->positive($marketPrice, 'El precio de mercado');

        return $this->transaction(function () use ($userId, $botId, $marketPrice, $reason): int {
            $bot = $this->lockBot($userId, $botId);
            $position = $this->lockPosition($bot);

            if (bccomp($this->positionQuantity($position), '0', self::QUANTITY_SCALE) > 0) {
                throw new BotException('El bot ya tiene una posición abierta.');
            }

            $maximumOutlay = bcdiv(
                bcmul((string) $bot['cash_balance'], (string) $bot['position_percent'], 10),
                '100',
                self::MONEY_SCALE,
            );
            $feeFactor = bcadd('1', bcdiv((string) $bot['buy_fee_percent'], '100', 10), 10);
            $gross = bcdiv($maximumOutlay, $feeFactor, self::MONEY_SCALE);
            $cost = $this->commissions->buy($gross, (string) $bot['buy_fee_percent']);

            if (bccomp($cost['total'], (string) $bot['cash_balance'], self::MONEY_SCALE) > 0) {
                throw new BotException('El bot no tiene efectivo suficiente para la operación y su comisión.');
            }

            $quantity = bcdiv($gross, $marketPrice, self::QUANTITY_SCALE);

            if (bccomp($quantity, '0', self::QUANTITY_SCALE) <= 0) {
                throw new BotException('El presupuesto no permite adquirir una cantidad válida.');
            }

            $averagePrice = bcdiv($cost['total'], $quantity, self::MONEY_SCALE);
            $updateBot = $this->pdo->prepare(
                'UPDATE bot_config SET cash_balance = cash_balance - :total WHERE id = :bot_id',
            );
            $updateBot->execute(['total' => $cost['total'], 'bot_id' => $botId]);
            $updatePosition = $this->pdo->prepare(
                'UPDATE portfolio
                 SET quantity_available = :quantity, quantity_reserved = 0, average_price = :average_price
                 WHERE id = :position_id',
            );
            $updatePosition->execute([
                'quantity' => $quantity,
                'average_price' => $averagePrice,
                'position_id' => $position['id'],
            ]);

            return $this->record($bot, 'BUY', $marketPrice, $quantity, $cost['gross'], $cost['fee'], $cost['total'], null, $reason);
        });
    }

    public function sell(int $userId, int $botId, string $marketPrice, string $reason): int
    {
        $marketPrice = $this->positive($marketPrice, 'El precio de mercado');

        return $this->transaction(function () use ($userId, $botId, $marketPrice, $reason): int {
            $bot = $this->lockBot($userId, $botId);
            $position = $this->lockPosition($bot);
            $quantity = $this->positionQuantity($position);

            if (bccomp($quantity, '0', self::QUANTITY_SCALE) <= 0) {
                throw new BotException('El bot no tiene una posición que vender.');
            }

            $gross = bcmul($quantity, $marketPrice, self::MONEY_SCALE);
            $income = $this->commissions->sell($gross, (string) $bot['sell_fee_percent']);
            $costBasis = bcmul($quantity, (string) $position['average_price'], self::MONEY_SCALE);
            $realizedPnl = bcsub($income['net'], $costBasis, self::MONEY_SCALE);
            $updateBot = $this->pdo->prepare(
                'UPDATE bot_config SET cash_balance = cash_balance + :net WHERE id = :bot_id',
            );
            $updateBot->execute(['net' => $income['net'], 'bot_id' => $botId]);
            $updatePosition = $this->pdo->prepare(
                'UPDATE portfolio
                 SET quantity_available = 0, quantity_reserved = 0, average_price = 0,
                     realized_pnl = realized_pnl + :realized_pnl
                 WHERE id = :position_id',
            );
            $updatePosition->execute(['realized_pnl' => $realizedPnl, 'position_id' => $position['id']]);

            return $this->record($bot, 'SELL', $marketPrice, $quantity, $income['gross'], $income['fee'], $income['net'], $realizedPnl, $reason);
        });
    }

    /** @return array<string, mixed> */
    private function lockBot(int $userId, int $botId): array
    {
        $statement = $this->pdo->prepare(
            "SELECT b.*, u.buy_fee_percent, u.sell_fee_percent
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

        return $bot;
    }

    /** @param array<string, mixed> $bot @return array<string, mixed> */
    private function lockPosition(array $bot): array
    {
        $ownerKey = 'bot:' . $bot['id'];
        $insert = $this->pdo->prepare(
            "INSERT INTO portfolio (
                user_id, session_id, symbol, owner_type, owner_key, bot_config_id
             ) VALUES (
                :user_id, :session_id, :symbol, 'BOT', :owner_key, :bot_id
             ) ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)",
        );
        $insert->execute([
            'user_id' => $bot['user_id'],
            'session_id' => $bot['session_id'],
            'symbol' => $bot['symbol'],
            'owner_key' => $ownerKey,
            'bot_id' => $bot['id'],
        ]);

        $statement = $this->pdo->prepare(
            'SELECT * FROM portfolio
             WHERE session_id = :session_id AND symbol = :symbol AND owner_key = :owner_key
             FOR UPDATE',
        );
        $statement->execute([
            'session_id' => $bot['session_id'],
            'symbol' => $bot['symbol'],
            'owner_key' => $ownerKey,
        ]);
        $position = $statement->fetch();

        if (!is_array($position)) {
            throw new BotException('No se pudo preparar la posición del bot.');
        }

        return $position;
    }

    /** @param array<string, mixed> $position */
    private function positionQuantity(array $position): string
    {
        return bcadd(
            (string) $position['quantity_available'],
            (string) $position['quantity_reserved'],
            self::QUANTITY_SCALE,
        );
    }

    /** @param array<string, mixed> $bot */
    private function record(
        array $bot,
        string $side,
        string $price,
        string $quantity,
        string $gross,
        string $fee,
        string $net,
        ?string $realizedPnl,
        string $reason,
    ): int {
        $source = $bot['type'] === 'AI' ? 'AI_BOT' : 'CONSERVATIVE_BOT';
        $feePercent = $side === 'BUY' ? $bot['buy_fee_percent'] : $bot['sell_fee_percent'];
        $order = $this->pdo->prepare(
            "INSERT INTO orders (
                user_id, session_id, bot_config_id, symbol, source, side, type, status,
                requested_quote_amount, requested_quantity, fee_percent, executed_price,
                executed_quantity, executed_at
             ) VALUES (
                :user_id, :session_id, :bot_id, :symbol, :source, :side, 'MARKET', 'EXECUTED',
                :quote_amount, :requested_quantity, :fee_percent, :price,
                :executed_quantity, UTC_TIMESTAMP()
             )",
        );
        $order->execute([
            'user_id' => $bot['user_id'],
            'session_id' => $bot['session_id'],
            'bot_id' => $bot['id'],
            'symbol' => $bot['symbol'],
            'source' => $source,
            'side' => $side,
            'quote_amount' => $side === 'BUY' ? $gross : null,
            'requested_quantity' => $quantity,
            'fee_percent' => $feePercent,
            'price' => $price,
            'executed_quantity' => $quantity,
        ]);
        $orderId = (int) $this->pdo->lastInsertId();

        $transaction = $this->pdo->prepare(
            'INSERT INTO transactions (
                user_id, session_id, order_id, bot_config_id, symbol, source, side,
                price, quantity, gross_amount, fee_amount, net_amount, realized_pnl
             ) VALUES (
                :user_id, :session_id, :order_id, :bot_id, :symbol, :source, :side,
                :price, :quantity, :gross, :fee, :net, :realized_pnl
             )',
        );
        $transaction->execute([
            'user_id' => $bot['user_id'],
            'session_id' => $bot['session_id'],
            'order_id' => $orderId,
            'bot_id' => $bot['id'],
            'symbol' => $bot['symbol'],
            'source' => $source,
            'side' => $side,
            'price' => $price,
            'quantity' => $quantity,
            'gross' => $gross,
            'fee' => $fee,
            'net' => $net,
            'realized_pnl' => $realizedPnl,
        ]);

        $log = $this->pdo->prepare(
            "INSERT INTO bot_logs (bot_config_id, user_id, level, event_type, message, context)
             VALUES (:bot_id, :user_id, 'INFO', :event_type, :message, :context)",
        );
        $log->execute([
            'bot_id' => $bot['id'],
            'user_id' => $bot['user_id'],
            'event_type' => 'TRADE_' . $side,
            'message' => $reason,
            'context' => json_encode(['order_id' => $orderId, 'price' => $price, 'quantity' => $quantity], JSON_THROW_ON_ERROR),
        ]);

        return $orderId;
    }

    private function positive(string $value, string $label): string
    {
        $value = trim($value);

        if (!is_numeric($value) || bccomp($value, '0', self::MONEY_SCALE) <= 0) {
            throw new BotException(sprintf('%s debe ser mayor que cero.', $label));
        }

        return bcadd($value, '0', self::MONEY_SCALE);
    }

    /** @template T @param callable(): T $operation @return T */
    private function transaction(callable $operation): mixed
    {
        $this->pdo->beginTransaction();

        try {
            $result = $operation();
            $this->pdo->commit();

            return $result;
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $error;
        }
    }
}
