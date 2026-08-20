<?php

declare(strict_types=1);

namespace App\Market\Application;

use App\Market\Domain\MarketDataException;

final class KlineMapper
{
    /**
     * @param array<int, mixed> $raw
     * @return array{time: int, open: float, high: float, low: float, close: float, volume: float}
     */
    public function map(array $raw): array
    {
        if (count($raw) < 6) {
            throw new MarketDataException('Binance devolvió una vela incompleta.');
        }

        return [
            'time' => (int) floor(((int) $raw[0]) / 1000),
            'open' => (float) $raw[1],
            'high' => (float) $raw[2],
            'low' => (float) $raw[3],
            'close' => (float) $raw[4],
            'volume' => (float) $raw[5],
        ];
    }
}

