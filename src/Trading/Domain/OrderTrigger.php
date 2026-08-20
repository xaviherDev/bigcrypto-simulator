<?php

declare(strict_types=1);

namespace App\Trading\Domain;

final class OrderTrigger
{
    public function isTriggered(string $type, string $side, string $targetPrice, string $marketPrice): bool
    {
        return match ([$type, $side]) {
            ['LIMIT', 'BUY'] => bccomp($marketPrice, $targetPrice, 8) <= 0,
            ['LIMIT', 'SELL'] => bccomp($marketPrice, $targetPrice, 8) >= 0,
            ['STOP_LOSS', 'SELL'] => bccomp($marketPrice, $targetPrice, 8) <= 0,
            default => false,
        };
    }
}

