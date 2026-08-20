<?php

declare(strict_types=1);

namespace App\Market\Domain;

use ValueError;

enum CandleInterval: string
{
    case ONE_MINUTE = '1m';
    case FIVE_MINUTES = '5m';
    case FIFTEEN_MINUTES = '15m';
    case ONE_HOUR = '1h';

    public static function fromInput(string $value): self
    {
        try {
            return self::from(trim($value));
        } catch (ValueError) {
            throw new MarketDataException('Temporalidad no permitida.');
        }
    }
}

