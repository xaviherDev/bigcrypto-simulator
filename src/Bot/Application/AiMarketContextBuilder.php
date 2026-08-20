<?php

declare(strict_types=1);

namespace App\Bot\Application;

use App\Bot\Domain\BotException;

final class AiMarketContextBuilder
{
    /**
     * @param array<string, list<array{time: int, open: float, high: float, low: float, close: float, volume: float}>> $candlesByInterval
     * @return array{symbol: string, generated_at: string, timeframes: array<string, array<string, mixed>>}
     */
    public function build(string $symbol, array $candlesByInterval): array
    {
        $timeframes = [];

        foreach (['1m', '5m', '15m', '1h'] as $interval) {
            $candles = $candlesByInterval[$interval] ?? [];

            if (count($candles) < 22) {
                throw new BotException(sprintf('No hay suficientes velas cerradas de %s para el análisis IA.', $interval));
            }

            $closes = array_map(static fn (array $candle): float => (float) $candle['close'], $candles);
            $recent = array_slice($candles, -20);
            $lastClose = (float) $closes[array_key_last($closes)];
            $high = max(array_map(static fn (array $candle): float => (float) $candle['high'], $recent));
            $low = min(array_map(static fn (array $candle): float => (float) $candle['low'], $recent));
            $timeframes[$interval] = [
                'last_close' => $lastClose,
                'sma_9' => $this->average(array_slice($closes, -9)),
                'sma_21' => $this->average(array_slice($closes, -21)),
                'volatility_percent' => $lastClose > 0 ? (($high - $low) / $lastClose) * 100 : 0,
                'candles' => array_map(
                    static fn (array $candle): array => [
                        'time' => $candle['time'],
                        'open' => $candle['open'],
                        'high' => $candle['high'],
                        'low' => $candle['low'],
                        'close' => $candle['close'],
                        'volume' => $candle['volume'],
                    ],
                    $recent,
                ),
            ];
        }

        return [
            'symbol' => $symbol,
            'generated_at' => gmdate(DATE_ATOM),
            'timeframes' => $timeframes,
        ];
    }

    /** @param list<float> $values */
    private function average(array $values): float
    {
        return array_sum($values) / count($values);
    }
}
