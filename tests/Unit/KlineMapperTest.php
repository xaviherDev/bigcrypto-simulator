<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Market\Application\KlineMapper;
use App\Market\Domain\MarketDataException;
use PHPUnit\Framework\TestCase;

final class KlineMapperTest extends TestCase
{
    public function testMapsBinanceKlineToChartFormat(): void
    {
        $mapped = (new KlineMapper())->map([
            1723910400000,
            '59000.10',
            '59500.20',
            '58800.30',
            '59200.40',
            '12.345',
        ]);

        self::assertSame(1723910400, $mapped['time']);
        self::assertSame(59000.10, $mapped['open']);
        self::assertSame(59500.20, $mapped['high']);
        self::assertSame(58800.30, $mapped['low']);
        self::assertSame(59200.40, $mapped['close']);
        self::assertSame(12.345, $mapped['volume']);
    }

    public function testRejectsIncompleteKline(): void
    {
        $this->expectException(MarketDataException::class);

        (new KlineMapper())->map([1723910400000, '1']);
    }
}

