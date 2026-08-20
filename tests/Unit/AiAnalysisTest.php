<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Bot\Application\AiMarketContextBuilder;
use App\Bot\Domain\AiAnalysisParser;
use App\Bot\Domain\BotException;
use PHPUnit\Framework\TestCase;

final class AiAnalysisTest extends TestCase
{
    public function testParsesStructuredAiDecision(): void
    {
        $analysis = (new AiAnalysisParser())->parse(json_encode([
            'decision' => 'buy',
            'confidence' => 8,
            'risk' => 4,
            'explanation' => 'Tendencia alcista confirmada en varias temporalidades.',
        ], JSON_THROW_ON_ERROR));

        self::assertSame([
            'decision' => 'BUY',
            'confidence' => 8,
            'risk' => 4,
            'explanation' => 'Tendencia alcista confirmada en varias temporalidades.',
        ], $analysis);
    }

    public function testRejectsInvalidAiDecision(): void
    {
        $this->expectException(BotException::class);
        (new AiAnalysisParser())->parse(
            '{"decision":"SHORT","confidence":10,"risk":2,"explanation":"No permitido"}',
        );
    }

    public function testBuildsFourTimeframeContextWithIndicators(): void
    {
        $candles = [];

        foreach (['1m', '5m', '15m', '1h'] as $interval) {
            $candles[$interval] = array_map(
                static fn (int $index): array => [
                    'time' => $index,
                    'open' => 100.0 + $index,
                    'high' => 102.0 + $index,
                    'low' => 99.0 + $index,
                    'close' => 101.0 + $index,
                    'volume' => 10.0 + $index,
                ],
                range(1, 30),
            );
        }

        $context = (new AiMarketContextBuilder())->build('BTCUSDT', $candles);
        self::assertSame('BTCUSDT', $context['symbol']);
        self::assertCount(4, $context['timeframes']);
        self::assertCount(20, $context['timeframes']['15m']['candles']);
        self::assertEqualsWithDelta(127.0, $context['timeframes']['1h']['sma_9'], 0.0001);
        self::assertEqualsWithDelta(121.0, $context['timeframes']['1h']['sma_21'], 0.0001);
    }
}
