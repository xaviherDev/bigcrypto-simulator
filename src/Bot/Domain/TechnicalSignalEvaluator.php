<?php

declare(strict_types=1);

namespace App\Bot\Domain;

final class TechnicalSignalEvaluator
{
    /**
     * @param list<array{time: int, open: float, high: float, low: float, close: float, volume?: float}> $candles
     * @param array<string, mixed> $parameters
     * @return array{entry: bool, opposite: bool, candle_time: int, reason: string}
     */
    public function evaluate(string $ruleType, array $parameters, array $candles): array
    {
        if (count($candles) < 2) {
            throw new BotException('No hay suficientes velas cerradas para evaluar la estrategia.');
        }

        return match ($ruleType) {
            'PRICE_THRESHOLD' => $this->priceThreshold($parameters, $candles),
            'SMA_CROSS' => $this->smaCross($parameters, $candles),
            'SUPPORT_RESISTANCE' => $this->supportResistance($parameters, $candles),
            default => throw new BotException('La regla técnica no es válida.'),
        };
    }

    /** @param array<string, mixed> $parameters @param list<array<string, mixed>> $candles */
    private function priceThreshold(array $parameters, array $candles): array
    {
        $threshold = (float) ($parameters['price'] ?? 0);
        $direction = (string) ($parameters['direction'] ?? '');
        $previous = (float) $candles[array_key_last($candles) - 1]['close'];
        $currentCandle = $candles[array_key_last($candles)];
        $current = (float) $currentCandle['close'];

        if ($threshold <= 0 || !in_array($direction, ['ABOVE', 'BELOW'], true)) {
            throw new BotException('Los parámetros del umbral de precio no son válidos.');
        }

        $crossedAbove = $previous < $threshold && $current >= $threshold;
        $crossedBelow = $previous > $threshold && $current <= $threshold;
        $entry = $direction === 'ABOVE' ? $crossedAbove : $crossedBelow;
        $opposite = $direction === 'ABOVE' ? $crossedBelow : $crossedAbove;

        return [
            'entry' => $entry,
            'opposite' => $opposite,
            'candle_time' => (int) $currentCandle['time'],
            'reason' => sprintf('Cruce %s del umbral %.8f.', $direction === 'ABOVE' ? 'alcista' : 'bajista', $threshold),
        ];
    }

    /** @param array<string, mixed> $parameters @param list<array<string, mixed>> $candles */
    private function smaCross(array $parameters, array $candles): array
    {
        $fast = (int) ($parameters['fast_period'] ?? 0);
        $slow = (int) ($parameters['slow_period'] ?? 0);

        if ($fast < 2 || $slow <= $fast || count($candles) < $slow + 1) {
            throw new BotException('No hay suficientes velas o los periodos SMA no son válidos.');
        }

        $closes = array_map(static fn (array $candle): float => (float) $candle['close'], $candles);
        $previousFast = $this->average(array_slice($closes, -$fast - 1, $fast));
        $previousSlow = $this->average(array_slice($closes, -$slow - 1, $slow));
        $currentFast = $this->average(array_slice($closes, -$fast));
        $currentSlow = $this->average(array_slice($closes, -$slow));
        $currentCandle = $candles[array_key_last($candles)];

        return [
            'entry' => $previousFast <= $previousSlow && $currentFast > $currentSlow,
            'opposite' => $previousFast >= $previousSlow && $currentFast < $currentSlow,
            'candle_time' => (int) $currentCandle['time'],
            'reason' => sprintf('Cruce SMA %d/%d.', $fast, $slow),
        ];
    }

    /** @param array<string, mixed> $parameters @param list<array<string, mixed>> $candles */
    private function supportResistance(array $parameters, array $candles): array
    {
        $lookback = (int) ($parameters['lookback'] ?? 0);
        $direction = (string) ($parameters['direction'] ?? '');

        if ($lookback < 5 || count($candles) < $lookback + 2 || !in_array($direction, ['BREAKOUT', 'BREAKDOWN'], true)) {
            throw new BotException('No hay suficientes velas o los parámetros del canal no son válidos.');
        }

        $channel = array_slice($candles, -$lookback - 2, $lookback);
        $resistance = max(array_map(static fn (array $candle): float => (float) $candle['high'], $channel));
        $support = min(array_map(static fn (array $candle): float => (float) $candle['low'], $channel));
        $previous = (float) $candles[array_key_last($candles) - 1]['close'];
        $currentCandle = $candles[array_key_last($candles)];
        $current = (float) $currentCandle['close'];
        $breakout = $previous <= $resistance && $current > $resistance;
        $breakdown = $previous >= $support && $current < $support;

        return [
            'entry' => $direction === 'BREAKOUT' ? $breakout : $breakdown,
            'opposite' => $direction === 'BREAKOUT' ? $breakdown : $breakout,
            'candle_time' => (int) $currentCandle['time'],
            'reason' => sprintf('Canal de %d velas: soporte %.8f, resistencia %.8f.', $lookback, $support, $resistance),
        ];
    }

    /** @param list<float> $values */
    private function average(array $values): float
    {
        return array_sum($values) / count($values);
    }
}
