<?php

declare(strict_types=1);

namespace App\Trading\Application;

use App\Market\Domain\SupportedSymbol;
use App\Trading\Domain\CommissionCalculator;
use App\Trading\Domain\TradingException;
use PDO;
use Throwable;

final class TradeService
{
    private const MONEY_SCALE = 8;
    private const QUANTITY_SCALE = 12;

    public function __construct(
        private readonly PDO $pdo,
        private readonly CommissionCalculator $commissions = new CommissionCalculator(),
    ) {
    }

    public function marketBuy(int $userId, SupportedSymbol $symbol, string $quoteAmount, string $marketPrice): int
    {
        $quoteAmount = $this->positive($quoteAmount, 'El importe de compra');
        $marketPrice = $this->positive($marketPrice, 'El precio de mercado');

        return $this->transaction(function () use ($userId, $symbol, $quoteAmount, $marketPrice): int {
            $account = $this->lockAccount($userId);
            $cost = $this->commissions->buy($quoteAmount, (string) $account['buy_fee_percent']);

            if (bccomp((string) $account['cash_balance'], $cost['total'], self::MONEY_SCALE) < 0) {
                throw new TradingException('No hay efectivo suficiente para realizar la compra y pagar su comisión.');
            }

            $quantity = bcdiv($quoteAmount, $marketPrice, self::QUANTITY_SCALE);
            $this->debitUserCash($userId, $cost['total']);
            $this->addManualPosition($account, $symbol, $quantity, $cost['total']);

            return $this->recordExecutedOrderAndTransaction(
                $account,
                $symbol,
                'BUY',
                $marketPrice,
                $quantity,
                $cost['gross'],
                $cost['fee'],
                $cost['total'],
                null,
            );
        });
    }

    public function marketSell(int $userId, SupportedSymbol $symbol, string $quantity, string $marketPrice): int
    {
        $quantity = $this->positive($quantity, 'La cantidad de venta', self::QUANTITY_SCALE);
        $marketPrice = $this->positive($marketPrice, 'El precio de mercado');

        return $this->transaction(function () use ($userId, $symbol, $quantity, $marketPrice): int {
            $account = $this->lockAccount($userId);
            $position = $this->lockManualPosition((int) $account['session_id'], $symbol);

            if (bccomp((string) $position['quantity_available'], $quantity, self::QUANTITY_SCALE) < 0) {
                throw new TradingException('No hay suficiente cantidad disponible para vender.');
            }

            $gross = bcmul($quantity, $marketPrice, self::MONEY_SCALE);
            $income = $this->commissions->sell($gross, (string) $account['sell_fee_percent']);
            $realizedPnl = bcsub(
                $income['net'],
                bcmul($quantity, (string) $position['average_price'], self::MONEY_SCALE),
                self::MONEY_SCALE,
            );

            $this->creditUserCash($userId, $income['net']);
            $this->removeAvailablePosition($position, $quantity, $realizedPnl);

            return $this->recordExecutedOrderAndTransaction(
                $account,
                $symbol,
                'SELL',
                $marketPrice,
                $quantity,
                $income['gross'],
                $income['fee'],
                $income['net'],
                $realizedPnl,
            );
        });
    }

    public function placeLimitBuy(int $userId, SupportedSymbol $symbol, string $quoteAmount, string $targetPrice): int
    {
        $quoteAmount = $this->positive($quoteAmount, 'El importe de compra');
        $targetPrice = $this->positive($targetPrice, 'El precio límite');

        return $this->transaction(function () use ($userId, $symbol, $quoteAmount, $targetPrice): int {
            $account = $this->lockAccount($userId);
            $cost = $this->commissions->buy($quoteAmount, (string) $account['buy_fee_percent']);

            if (bccomp((string) $account['cash_balance'], $cost['total'], self::MONEY_SCALE) < 0) {
                throw new TradingException('No hay efectivo suficiente para reservar esta orden.');
            }

            $this->debitUserCash($userId, $cost['total']);
            $statement = $this->pdo->prepare(
                "INSERT INTO orders (
                    user_id, session_id, symbol, source, side, type, status,
                    requested_quote_amount, target_price, reserved_quote, fee_percent
                 ) VALUES (
                    :user_id, :session_id, :symbol, 'MANUAL', 'BUY', 'LIMIT', 'PENDING',
                    :quote_amount, :target_price, :reserved_quote, :fee_percent
                 )",
            );
            $statement->execute([
                'user_id' => $userId,
                'session_id' => $account['session_id'],
                'symbol' => $symbol->value,
                'quote_amount' => $quoteAmount,
                'target_price' => $targetPrice,
                'reserved_quote' => $cost['total'],
                'fee_percent' => $account['buy_fee_percent'],
            ]);

            return (int) $this->pdo->lastInsertId();
        });
    }

    public function placePendingSell(
        int $userId,
        SupportedSymbol $symbol,
        string $quantity,
        string $targetPrice,
        string $type,
    ): int {
        $quantity = $this->positive($quantity, 'La cantidad de venta', self::QUANTITY_SCALE);
        $targetPrice = $this->positive($targetPrice, 'El precio objetivo');
        $type = strtoupper($type);

        if (!in_array($type, ['LIMIT', 'STOP_LOSS'], true)) {
            throw new TradingException('Tipo de orden pendiente no permitido.');
        }

        return $this->transaction(function () use ($userId, $symbol, $quantity, $targetPrice, $type): int {
            $account = $this->lockAccount($userId);
            $position = $this->lockManualPosition((int) $account['session_id'], $symbol);

            if (bccomp((string) $position['quantity_available'], $quantity, self::QUANTITY_SCALE) < 0) {
                throw new TradingException('No hay suficiente cantidad disponible para reservar esta orden.');
            }

            $reserve = $this->pdo->prepare(
                'UPDATE portfolio
                 SET quantity_available = quantity_available - :available_quantity,
                     quantity_reserved = quantity_reserved + :reserved_quantity
                 WHERE id = :id',
            );
            $reserve->execute([
                'available_quantity' => $quantity,
                'reserved_quantity' => $quantity,
                'id' => $position['id'],
            ]);

            $statement = $this->pdo->prepare(
                "INSERT INTO orders (
                    user_id, session_id, symbol, source, side, type, status,
                    requested_quantity, target_price, reserved_quantity, fee_percent
                 ) VALUES (
                    :user_id, :session_id, :symbol, 'MANUAL', 'SELL', :type, 'PENDING',
                    :quantity, :target_price, :reserved_quantity, :fee_percent
                 )",
            );
            $statement->execute([
                'user_id' => $userId,
                'session_id' => $account['session_id'],
                'symbol' => $symbol->value,
                'type' => $type,
                'quantity' => $quantity,
                'target_price' => $targetPrice,
                'reserved_quantity' => $quantity,
                'fee_percent' => $account['sell_fee_percent'],
            ]);

            return (int) $this->pdo->lastInsertId();
        });
    }

    public function cancelPending(int $userId, int $orderId): void
    {
        $this->transaction(function () use ($userId, $orderId): void {
            $account = $this->lockAccount($userId);
            $statement = $this->pdo->prepare(
                "SELECT * FROM orders
                 WHERE id = :id AND user_id = :user_id AND session_id = :session_id
                 FOR UPDATE",
            );
            $statement->execute([
                'id' => $orderId,
                'user_id' => $userId,
                'session_id' => $account['session_id'],
            ]);
            $order = $statement->fetch();

            if (!is_array($order) || $order['status'] !== 'PENDING') {
                throw new TradingException('La orden no existe o ya no está pendiente.');
            }

            if ($order['side'] === 'BUY') {
                $this->creditUserCash($userId, (string) $order['reserved_quote']);
            } else {
                $position = $this->lockManualPosition((int) $account['session_id'], SupportedSymbol::fromInput((string) $order['symbol']));
                $release = $this->pdo->prepare(
                    'UPDATE portfolio
                     SET quantity_available = quantity_available + :available_quantity,
                         quantity_reserved = quantity_reserved - :reserved_quantity
                     WHERE id = :id',
                );
                $release->execute([
                    'available_quantity' => $order['reserved_quantity'],
                    'reserved_quantity' => $order['reserved_quantity'],
                    'id' => $position['id'],
                ]);
            }

            $cancel = $this->pdo->prepare(
                "UPDATE orders
                 SET status = 'CANCELLED', reserved_quote = 0, reserved_quantity = 0
                 WHERE id = :id",
            );
            $cancel->execute(['id' => $orderId]);
        });
    }

    public function executePending(int $orderId, string $marketPrice): bool
    {
        $marketPrice = $this->positive($marketPrice, 'El precio de mercado');
        $lookup = $this->pdo->prepare("SELECT user_id FROM orders WHERE id = :id AND status = 'PENDING'");
        $lookup->execute(['id' => $orderId]);
        $userId = $lookup->fetchColumn();

        if ($userId === false) {
            return false;
        }

        return $this->transaction(function () use ($orderId, $marketPrice, $userId): bool {
            $account = $this->lockAccount((int) $userId);
            $statement = $this->pdo->prepare(
                "SELECT * FROM orders WHERE id = :id AND status = 'PENDING' FOR UPDATE",
            );
            $statement->execute(['id' => $orderId]);
            $order = $statement->fetch();

            if (!is_array($order)) {
                return false;
            }

            $symbol = SupportedSymbol::fromInput((string) $order['symbol']);

            if ($order['side'] === 'BUY') {
                $gross = (string) $order['requested_quote_amount'];
                $fee = $this->commissions->buy($gross, (string) $order['fee_percent']);
                $quantity = bcdiv($gross, $marketPrice, self::QUANTITY_SCALE);
                $this->addManualPosition($account, $symbol, $quantity, $fee['total']);
                $realizedPnl = null;
                $net = $fee['total'];
                $feeAmount = $fee['fee'];
            } else {
                $quantity = (string) $order['reserved_quantity'];
                $position = $this->lockManualPosition((int) $account['session_id'], $symbol);

                if (bccomp((string) $position['quantity_reserved'], $quantity, self::QUANTITY_SCALE) < 0) {
                    throw new TradingException('La reserva de activos de la orden es inconsistente.');
                }

                $gross = bcmul($quantity, $marketPrice, self::MONEY_SCALE);
                $income = $this->commissions->sell($gross, (string) $order['fee_percent']);
                $realizedPnl = bcsub(
                    $income['net'],
                    bcmul($quantity, (string) $position['average_price'], self::MONEY_SCALE),
                    self::MONEY_SCALE,
                );
                $this->creditUserCash((int) $userId, $income['net']);
                $this->removeReservedPosition($position, $quantity, $realizedPnl);
                $net = $income['net'];
                $feeAmount = $income['fee'];
            }

            $update = $this->pdo->prepare(
                "UPDATE orders
                 SET status = 'EXECUTED', executed_price = :price, executed_quantity = :quantity,
                     reserved_quote = 0, reserved_quantity = 0, executed_at = UTC_TIMESTAMP()
                 WHERE id = :id",
            );
            $update->execute(['price' => $marketPrice, 'quantity' => $quantity, 'id' => $orderId]);
            $this->recordTransaction(
                $account,
                $symbol,
                (string) $order['side'],
                $marketPrice,
                $quantity,
                $gross,
                $feeAmount,
                $net,
                $realizedPnl,
                $orderId,
            );

            return true;
        });
    }

    /** @return array<string, mixed> */
    private function lockAccount(int $userId): array
    {
        $statement = $this->pdo->prepare(
            "SELECT u.id, u.cash_balance, u.buy_fee_percent, u.sell_fee_percent,
                    s.id AS session_id
             FROM users u
             INNER JOIN simulation_sessions s ON s.user_id = u.id AND s.status = 'ACTIVE'
             WHERE u.id = :user_id AND u.status = 'ACTIVE'
             FOR UPDATE",
        );
        $statement->execute(['user_id' => $userId]);
        $account = $statement->fetch();

        if (!is_array($account)) {
            throw new TradingException('La cuenta o su simulación activa no están disponibles.');
        }

        return $account;
    }

    /** @param array<string, mixed> $account */
    private function addManualPosition(
        array $account,
        SupportedSymbol $symbol,
        string $quantity,
        string $totalCost,
    ): void {
        $insert = $this->pdo->prepare(
            "INSERT INTO portfolio (
                user_id, session_id, symbol, owner_type, owner_key, quantity_available, average_price
             ) VALUES (
                :user_id, :session_id, :symbol, 'MANUAL', 'manual', 0, 0
             ) ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)",
        );
        $insert->execute([
            'user_id' => $account['id'],
            'session_id' => $account['session_id'],
            'symbol' => $symbol->value,
        ]);

        $position = $this->lockManualPosition((int) $account['session_id'], $symbol);
        $oldAvailable = (string) $position['quantity_available'];
        $oldTotalQuantity = bcadd($oldAvailable, (string) $position['quantity_reserved'], self::QUANTITY_SCALE);
        $newAvailable = bcadd($oldAvailable, $quantity, self::QUANTITY_SCALE);
        $newTotalQuantity = bcadd($oldTotalQuantity, $quantity, self::QUANTITY_SCALE);
        $oldCost = bcmul($oldTotalQuantity, (string) $position['average_price'], self::MONEY_SCALE);
        $newAverage = bcdiv(bcadd($oldCost, $totalCost, self::MONEY_SCALE), $newTotalQuantity, self::MONEY_SCALE);
        $update = $this->pdo->prepare(
            'UPDATE portfolio
             SET quantity_available = :quantity, average_price = :average_price
             WHERE id = :id',
        );
        $update->execute([
            'quantity' => $newAvailable,
            'average_price' => $newAverage,
            'id' => $position['id'],
        ]);
    }

    /** @return array<string, mixed> */
    private function lockManualPosition(int $sessionId, SupportedSymbol $symbol): array
    {
        $statement = $this->pdo->prepare(
            "SELECT * FROM portfolio
             WHERE session_id = :session_id AND symbol = :symbol AND owner_key = 'manual'
             FOR UPDATE",
        );
        $statement->execute(['session_id' => $sessionId, 'symbol' => $symbol->value]);
        $position = $statement->fetch();

        if (!is_array($position)) {
            throw new TradingException('No existe una posición manual para este activo.');
        }

        return $position;
    }

    /** @param array<string, mixed> $position */
    private function removeAvailablePosition(array $position, string $quantity, string $realizedPnl): void
    {
        $remaining = bcsub((string) $position['quantity_available'], $quantity, self::QUANTITY_SCALE);
        $this->updateReducedPosition($position, $remaining, (string) $position['quantity_reserved'], $realizedPnl);
    }

    /** @param array<string, mixed> $position */
    private function removeReservedPosition(array $position, string $quantity, string $realizedPnl): void
    {
        $remainingReserved = bcsub((string) $position['quantity_reserved'], $quantity, self::QUANTITY_SCALE);
        $this->updateReducedPosition($position, (string) $position['quantity_available'], $remainingReserved, $realizedPnl);
    }

    /** @param array<string, mixed> $position */
    private function updateReducedPosition(
        array $position,
        string $available,
        string $reserved,
        string $realizedPnl,
    ): void {
        $isEmpty = bccomp(bcadd($available, $reserved, self::QUANTITY_SCALE), '0', self::QUANTITY_SCALE) === 0;
        $statement = $this->pdo->prepare(
            'UPDATE portfolio
             SET quantity_available = :available, quantity_reserved = :reserved,
                 average_price = :average_price, realized_pnl = realized_pnl + :realized_pnl
             WHERE id = :id',
        );
        $statement->execute([
            'available' => $available,
            'reserved' => $reserved,
            'average_price' => $isEmpty ? '0' : $position['average_price'],
            'realized_pnl' => $realizedPnl,
            'id' => $position['id'],
        ]);
    }

    /** @param array<string, mixed> $account */
    private function recordExecutedOrderAndTransaction(
        array $account,
        SupportedSymbol $symbol,
        string $side,
        string $price,
        string $quantity,
        string $gross,
        string $fee,
        string $net,
        ?string $realizedPnl,
    ): int {
        $order = $this->pdo->prepare(
            "INSERT INTO orders (
                user_id, session_id, symbol, source, side, type, status,
                requested_quote_amount, requested_quantity, fee_percent,
                executed_price, executed_quantity, executed_at
             ) VALUES (
                :user_id, :session_id, :symbol, 'MANUAL', :side, 'MARKET', 'EXECUTED',
                :quote_amount, :requested_quantity, :fee_percent, :price, :executed_quantity, UTC_TIMESTAMP()
             )",
        );
        $order->execute([
            'user_id' => $account['id'],
            'session_id' => $account['session_id'],
            'symbol' => $symbol->value,
            'side' => $side,
            'quote_amount' => $side === 'BUY' ? $gross : null,
            'requested_quantity' => $quantity,
            'executed_quantity' => $quantity,
            'fee_percent' => $side === 'BUY' ? $account['buy_fee_percent'] : $account['sell_fee_percent'],
            'price' => $price,
        ]);
        $orderId = (int) $this->pdo->lastInsertId();
        $this->recordTransaction($account, $symbol, $side, $price, $quantity, $gross, $fee, $net, $realizedPnl, $orderId);

        return $orderId;
    }

    /** @param array<string, mixed> $account */
    private function recordTransaction(
        array $account,
        SupportedSymbol $symbol,
        string $side,
        string $price,
        string $quantity,
        string $gross,
        string $fee,
        string $net,
        ?string $realizedPnl,
        int $orderId,
    ): void {
        $statement = $this->pdo->prepare(
            "INSERT INTO transactions (
                user_id, session_id, order_id, symbol, source, side, price, quantity,
                gross_amount, fee_amount, net_amount, realized_pnl
             ) VALUES (
                :user_id, :session_id, :order_id, :symbol, 'MANUAL', :side, :price, :quantity,
                :gross, :fee, :net, :realized_pnl
             )",
        );
        $statement->execute([
            'user_id' => $account['id'],
            'session_id' => $account['session_id'],
            'order_id' => $orderId,
            'symbol' => $symbol->value,
            'side' => $side,
            'price' => $price,
            'quantity' => $quantity,
            'gross' => $gross,
            'fee' => $fee,
            'net' => $net,
            'realized_pnl' => $realizedPnl,
        ]);
    }

    private function debitUserCash(int $userId, string $amount): void
    {
        $statement = $this->pdo->prepare('UPDATE users SET cash_balance = cash_balance - :amount WHERE id = :id');
        $statement->execute(['amount' => $amount, 'id' => $userId]);
    }

    private function creditUserCash(int $userId, string $amount): void
    {
        $statement = $this->pdo->prepare('UPDATE users SET cash_balance = cash_balance + :amount WHERE id = :id');
        $statement->execute(['amount' => $amount, 'id' => $userId]);
    }

    private function positive(string $value, string $label, int $scale = self::MONEY_SCALE): string
    {
        $value = trim($value);

        if (!is_numeric($value) || bccomp($value, '0', $scale) <= 0) {
            throw new TradingException(sprintf('%s debe ser mayor que cero.', $label));
        }

        return bcadd($value, '0', $scale);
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
