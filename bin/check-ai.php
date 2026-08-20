#!/usr/bin/env php
<?php

declare(strict_types=1);

use App\Bot\Application\AiMarketContextBuilder;
use App\Bot\Infrastructure\GeminiClient;
use App\Market\Domain\CandleInterval;
use App\Market\Domain\SupportedSymbol;
use App\Market\Infrastructure\BinanceMarketDataClient;

require dirname(__DIR__) . '/bootstrap/app.php';

$symbolInput = strtoupper((string) ($argv[1] ?? 'BTCUSDT'));

try {
    $symbol = SupportedSymbol::fromInput($symbolInput);
    $market = BinanceMarketDataClient::fromEnvironment();
    $candles = [];

    foreach (CandleInterval::cases() as $interval) {
        $series = $market->klines($symbol, $interval, 32);

        if ($series !== []) {
            array_pop($series); // La última vela todavía puede estar abierta.
        }

        $candles[$interval->value] = $series;
    }

    $context = (new AiMarketContextBuilder())->build($symbol->value, $candles);
    $result = GeminiClient::fromEnvironment()->analyze($context);
    $analysis = $result['analysis'];

    fwrite(STDOUT, sprintf(
        "Gemini OK para %s\nDecisión: %s\nConfianza: %d/10\nRiesgo: %d/10\nJustificación: %s\n",
        $symbol->value,
        $analysis['decision'],
        $analysis['confidence'],
        $analysis['risk'],
        $analysis['explanation'],
    ));
} catch (Throwable $error) {
    fwrite(STDERR, 'Gemini ERROR: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
