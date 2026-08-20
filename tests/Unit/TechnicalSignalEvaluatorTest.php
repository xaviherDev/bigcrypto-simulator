<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Bot\Domain\TechnicalSignalEvaluator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TechnicalSignalEvaluatorTest extends TestCase
{
    /** @return iterable<string, array{string, list<float>, bool, bool}> */
    public static function thresholdCases(): iterable
    {
        yield 'new upward crossing' => ['ABOVE', [99, 101], true, false];
        yield 'maintained above is not new' => ['ABOVE', [101, 102], false, false];
        yield 'opposite crossing' => ['ABOVE', [101, 99], false, true];
        yield 'new downward crossing' => ['BELOW', [101, 99], true, false];
    }

    /** @param list<float> $closes */
    #[DataProvider('thresholdCases')]
    public function testEvaluatesPriceThresholdEdges(string $direction, array $closes, bool $entry, bool $opposite): void
    {
        $signal = (new TechnicalSignalEvaluator())->evaluate(
            'PRICE_THRESHOLD',
            ['price' => 100, 'direction' => $direction],
            $this->candles($closes),
        );

        self::assertSame($entry, $signal['entry']);
        self::assertSame($opposite, $signal['opposite']);
        self::assertSame(count($closes), $signal['candle_time']);
    }

    public function testEvaluatesBullishAndBearishSmaCrosses(): void
    {
        $evaluator = new TechnicalSignalEvaluator();
        $parameters = ['fast_period' => 2, 'slow_period' => 3];

        $bullish = $evaluator->evaluate('SMA_CROSS', $parameters, $this->candles([4, 3, 2, 5]));
        $bearish = $evaluator->evaluate('SMA_CROSS', $parameters, $this->candles([2, 3, 4, 1]));

        self::assertTrue($bullish['entry']);
        self::assertFalse($bullish['opposite']);
        self::assertFalse($bearish['entry']);
        self::assertTrue($bearish['opposite']);
    }

    public function testEvaluatesSupportAndResistanceBreaks(): void
    {
        $evaluator = new TechnicalSignalEvaluator();
        $channel = [7, 8, 7, 8, 7];

        $breakout = $evaluator->evaluate(
            'SUPPORT_RESISTANCE',
            ['lookback' => 5, 'direction' => 'BREAKOUT'],
            $this->candles([...$channel, 9, 11], 1, 10, 5),
        );
        $breakdown = $evaluator->evaluate(
            'SUPPORT_RESISTANCE',
            ['lookback' => 5, 'direction' => 'BREAKDOWN'],
            $this->candles([...$channel, 6, 4], 1, 10, 5),
        );

        self::assertTrue($breakout['entry']);
        self::assertFalse($breakout['opposite']);
        self::assertTrue($breakdown['entry']);
        self::assertFalse($breakdown['opposite']);
    }

    /**
     * @param list<float> $closes
     * @return list<array{time: int, open: float, high: float, low: float, close: float, volume: float}>
     */
    private function candles(array $closes, float $spread = 0.5, ?float $fixedHigh = null, ?float $fixedLow = null): array
    {
        return array_map(
            static fn (float $close, int $index): array => [
                'time' => $index + 1,
                'open' => $close,
                'high' => $fixedHigh ?? $close + $spread,
                'low' => $fixedLow ?? $close - $spread,
                'close' => $close,
                'volume' => 1.0,
            ],
            $closes,
            array_keys($closes),
        );
    }
}
