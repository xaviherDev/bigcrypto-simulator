<?php

declare(strict_types=1);

namespace App\Market\Infrastructure;

use App\Market\Application\KlineMapper;
use App\Market\Domain\CandleInterval;
use App\Market\Domain\MarketDataException;
use App\Market\Domain\SupportedSymbol;
use App\Shared\Config\Env;
use JsonException;

final class BinanceMarketDataClient
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly KlineMapper $klineMapper = new KlineMapper(),
    ) {
    }

    public static function fromEnvironment(): self
    {
        return new self(rtrim(Env::string('BINANCE_BASE_URL', 'https://data-api.binance.vision'), '/'));
    }

    /** @return array<string, string> */
    public function prices(): array
    {
        $payload = $this->get('/api/v3/ticker/price', [
            'symbols' => json_encode(SupportedSymbol::values(), JSON_THROW_ON_ERROR),
        ]);

        if (!is_array($payload)) {
            throw new MarketDataException('Respuesta de precios no válida.');
        }

        $prices = [];

        foreach ($payload as $item) {
            if (!is_array($item) || !isset($item['symbol'], $item['price'])) {
                continue;
            }

            $symbol = (string) $item['symbol'];

            if (in_array($symbol, SupportedSymbol::values(), true) && is_numeric($item['price'])) {
                $prices[$symbol] = (string) $item['price'];
            }
        }

        if (count($prices) !== count(SupportedSymbol::cases())) {
            throw new MarketDataException('No se recibieron todos los precios solicitados.');
        }

        return $prices;
    }

    public function price(SupportedSymbol $symbol): string
    {
        $payload = $this->get('/api/v3/ticker/price', ['symbol' => $symbol->value]);

        if (!is_array($payload) || !isset($payload['price']) || !is_numeric($payload['price'])) {
            throw new MarketDataException('Binance devolvió un precio no válido.');
        }

        return (string) $payload['price'];
    }

    /**
     * @return list<array{time: int, open: float, high: float, low: float, close: float, volume: float}>
     */
    public function klines(SupportedSymbol $symbol, CandleInterval $interval, int $limit = 200): array
    {
        if ($limit < 1 || $limit > 500) {
            throw new MarketDataException('El número de velas debe estar entre 1 y 500.');
        }

        $payload = $this->get('/api/v3/klines', [
            'symbol' => $symbol->value,
            'interval' => $interval->value,
            'limit' => $limit,
        ]);

        if (!is_array($payload)) {
            throw new MarketDataException('Respuesta de velas no válida.');
        }

        return array_map(
            fn (mixed $raw): array => $this->klineMapper->map(is_array($raw) ? $raw : []),
            $payload,
        );
    }

    /** @return mixed */
    private function get(string $path, array $query): mixed
    {
        $url = $this->baseUrl . $path . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        $handle = curl_init($url);

        if ($handle === false) {
            throw new MarketDataException('No se pudo iniciar la conexión con Binance.');
        }

        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_USERAGENT => 'CryptoSimulatorTFM/1.0',
        ]);

        $body = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $curlError = curl_error($handle);
        curl_close($handle);

        if (!is_string($body) || $curlError !== '') {
            throw new MarketDataException('No se pudo consultar Binance en este momento.');
        }

        if ($status !== 200) {
            throw new MarketDataException(sprintf('Binance respondió con estado HTTP %d.', $status));
        }

        try {
            return json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new MarketDataException('Binance devolvió una respuesta JSON no válida.');
        }
    }
}

