<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Trading\Domain\CommissionCalculator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CommissionCalculator::class)]
final class CommissionCalculatorTest extends TestCase
{
    public function testCalculatesBuyFeeAndTotal(): void
    {
        $result = (new CommissionCalculator())->buy('1000', '0.1');

        self::assertSame('1000.00000000', $result['gross']);
        self::assertSame('1.00000000', $result['fee']);
        self::assertSame('1001.00000000', $result['total']);
    }

    public function testCalculatesSellFeeAndNetIncome(): void
    {
        $result = (new CommissionCalculator())->sell('1000', '0.1');

        self::assertSame('1000.00000000', $result['gross']);
        self::assertSame('1.00000000', $result['fee']);
        self::assertSame('999.00000000', $result['net']);
    }

    public function testRejectsInvalidFeePercentage(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new CommissionCalculator())->buy('1000', '100.1');
    }
}

