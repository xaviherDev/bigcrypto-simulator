<?php

declare(strict_types=1);

namespace App\Account\Application;

use App\Trading\Domain\TradingException;
use PDO;

final class UpdateTradingFees
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function execute(int $userId, string $buyFee, string $sellFee): void
    {
        $buyFee = $this->validate($buyFee, 'La comisión de compra');
        $sellFee = $this->validate($sellFee, 'La comisión de venta');
        $statement = $this->pdo->prepare(
            "UPDATE users
             SET buy_fee_percent = :buy_fee, sell_fee_percent = :sell_fee
             WHERE id = :id AND status = 'ACTIVE'",
        );
        $statement->execute([
            'buy_fee' => $buyFee,
            'sell_fee' => $sellFee,
            'id' => $userId,
        ]);

        if ($statement->rowCount() !== 1) {
            throw new TradingException('No se pudo actualizar la configuración de comisiones.');
        }
    }

    private function validate(string $value, string $label): string
    {
        $value = trim(str_replace(',', '.', $value));

        if (!preg_match('/^(?:[0-4](?:\.\d{1,3})?|5(?:\.0{1,3})?)$/', $value)) {
            throw new TradingException(sprintf('%s debe estar entre 0 y 5 con un máximo de tres decimales.', $label));
        }

        if (bccomp($value, '0', 5) < 0 || bccomp($value, '5', 5) > 0) {
            throw new TradingException(sprintf('%s debe estar entre 0 y 5.', $label));
        }

        return bcadd($value, '0', 5);
    }
}
