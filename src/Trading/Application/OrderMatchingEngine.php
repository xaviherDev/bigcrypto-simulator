<?php

declare(strict_types=1);

namespace App\Trading\Application;

use App\Trading\Domain\OrderTrigger;
use PDO;
use Throwable;

final class OrderMatchingEngine
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly TradeService $trades,
        private readonly OrderTrigger $trigger = new OrderTrigger(),
    ) {
    }

    /**
     * @param array<string, string> $prices
     * @return array{checked: int, executed: int, errors: list<string>}
     */
    public function run(array $prices): array
    {
        $statement = $this->pdo->query(
            "SELECT id, symbol, side, type, target_price
             FROM orders
             WHERE status = 'PENDING'
             ORDER BY id ASC",
        );
        $orders = $statement->fetchAll();
        $executed = 0;
        $errors = [];

        foreach ($orders as $order) {
            $symbol = (string) $order['symbol'];
            $marketPrice = $prices[$symbol] ?? null;

            if ($marketPrice === null) {
                continue;
            }

            if (!$this->trigger->isTriggered(
                (string) $order['type'],
                (string) $order['side'],
                (string) $order['target_price'],
                $marketPrice,
            )) {
                continue;
            }

            try {
                if ($this->trades->executePending((int) $order['id'], $marketPrice)) {
                    $executed++;
                }
            } catch (Throwable $error) {
                $errors[] = sprintf('Order %d: %s', (int) $order['id'], $error->getMessage());
            }
        }

        return [
            'checked' => count($orders),
            'executed' => $executed,
            'errors' => $errors,
        ];
    }
}

