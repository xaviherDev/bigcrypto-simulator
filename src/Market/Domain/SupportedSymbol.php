<?php

declare(strict_types=1);

namespace App\Market\Domain;

use ValueError;

enum SupportedSymbol: string
{
    case BTC = 'BTCUSDT';
    case ETH = 'ETHUSDT';
    case SOL = 'SOLUSDT';
    case BNB = 'BNBUSDT';
    case XRP = 'XRPUSDT';
    case DOGE = 'DOGEUSDT';

    public static function fromInput(string $value): self
    {
        try {
            return self::from(strtoupper(trim($value)));
        } catch (ValueError) {
            throw new MarketDataException('Par de mercado no permitido.');
        }
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $symbol): string => $symbol->value, self::cases());
    }

    public function asset(): string
    {
        return str_replace('USDT', '', $this->value);
    }
}

