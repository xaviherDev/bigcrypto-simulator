<?php

declare(strict_types=1);

namespace App\Trading\Domain;

use InvalidArgumentException;

final class CommissionCalculator
{
    private const SCALE = 8;

    /** @return array{gross: string, fee: string, total: string} */
    public function buy(string $grossAmount, string $feePercent): array
    {
        $this->assertNonNegative($grossAmount, 'gross amount');
        $this->assertPercentage($feePercent);

        $fee = $this->fee($grossAmount, $feePercent);

        return [
            'gross' => $this->normalize($grossAmount),
            'fee' => $fee,
            'total' => bcadd($grossAmount, $fee, self::SCALE),
        ];
    }

    /** @return array{gross: string, fee: string, net: string} */
    public function sell(string $grossAmount, string $feePercent): array
    {
        $this->assertNonNegative($grossAmount, 'gross amount');
        $this->assertPercentage($feePercent);

        $fee = $this->fee($grossAmount, $feePercent);

        return [
            'gross' => $this->normalize($grossAmount),
            'fee' => $fee,
            'net' => bcsub($grossAmount, $fee, self::SCALE),
        ];
    }

    private function fee(string $grossAmount, string $feePercent): string
    {
        return bcdiv(bcmul($grossAmount, $feePercent, 12), '100', self::SCALE);
    }

    private function normalize(string $amount): string
    {
        return bcadd($amount, '0', self::SCALE);
    }

    private function assertPercentage(string $percentage): void
    {
        if (bccomp($percentage, '0', self::SCALE) < 0 || bccomp($percentage, '100', self::SCALE) > 0) {
            throw new InvalidArgumentException('Fee percentage must be between 0 and 100.');
        }
    }

    private function assertNonNegative(string $amount, string $field): void
    {
        if (!is_numeric($amount) || bccomp($amount, '0', self::SCALE) < 0) {
            throw new InvalidArgumentException(sprintf('%s must be a non-negative number.', ucfirst($field)));
        }
    }
}

