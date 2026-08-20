<?php

declare(strict_types=1);

namespace App\Bot\Infrastructure;

use App\Bot\Domain\AiAnalysisParser;
use App\Bot\Domain\BotException;
use App\Shared\Config\Env;
use JsonException;

final class GeminiClient
{
    public function __construct(
        private readonly string $apiKey,
        private readonly string $model,
        private readonly string $baseUrl = 'https://generativelanguage.googleapis.com/v1beta',
        private readonly AiAnalysisParser $parser = new AiAnalysisParser(),
    ) {
    }

    public static function fromEnvironment(): self
    {
        return new self(
            Env::string('GEMINI_API_KEY'),
            Env::string('AI_MODEL', 'gemini-3.5-flash-lite'),
        );
    }

    /**
     * @param array<string, mixed> $marketContext
     * @return array{analysis: array{decision: string, confidence: int, risk: int, explanation: string}, raw: array<string, mixed>}
     */
    public function analyze(array $marketContext): array
    {
        $payload = $this->payload($marketContext);
        $url = sprintf('%s/models/%s:generateContent', rtrim($this->baseUrl, '/'), rawurlencode($this->model));
        $handle = curl_init($url);

        if ($handle === false) {
            throw new BotException('No se pudo iniciar la conexión con Gemini.');
        }

        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 25,
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Accept: application/json',
                'x-goog-api-key: ' . $this->apiKey,
            ],
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR),
            CURLOPT_USERAGENT => 'CryptoSimulatorTFM/1.0',
        ]);

        $body = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $curlError = curl_error($handle);
        curl_close($handle);

        if (!is_string($body) || $curlError !== '') {
            throw new BotException('No se pudo consultar Gemini en este momento.');
        }

        try {
            $response = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new BotException('Gemini devolvió una respuesta HTTP no válida.', previous: $error);
        }

        if ($status === 429) {
            throw new BotException('Gemini ha rechazado la petición por límite de cuota.');
        }

        if ($status !== 200 || !is_array($response)) {
            $providerMessage = is_array($response) && is_string($response['error']['message'] ?? null)
                ? mb_substr(trim((string) $response['error']['message']), 0, 500)
                : null;

            throw new BotException(sprintf(
                'Gemini respondió con estado HTTP %d%s.',
                $status,
                $providerMessage === null || $providerMessage === '' ? '' : ': ' . $providerMessage,
            ));
        }

        $text = $response['candidates'][0]['content']['parts'][0]['text'] ?? null;

        if (!is_string($text)) {
            throw new BotException('Gemini no devolvió contenido analizable.');
        }

        return ['analysis' => $this->parser->parse($text), 'raw' => $response];
    }

    /** @param array<string, mixed> $marketContext @return array<string, mixed> */
    private function payload(array $marketContext): array
    {
        $prompt = [
            'role' => 'Eres un analista técnico para una simulación educativa de paper trading, sin dinero real.',
            'instructions' => [
                'Analiza conjuntamente las cuatro temporalidades.',
                'No inventes datos ni uses información externa.',
                'Devuelve BUY, SELL o HOLD. SELL solo significa cerrar una posición larga; no existen cortos.',
                'La confianza y el riesgo deben ser enteros de 1 a 10.',
                'La explicación debe ser técnica, breve y en español.',
            ],
            'market' => $marketContext,
        ];

        return [
            'contents' => [[
                'role' => 'user',
                'parts' => [['text' => json_encode($prompt, JSON_THROW_ON_ERROR)]],
            ]],
            'generationConfig' => [
                'maxOutputTokens' => 300,
                'responseMimeType' => 'application/json',
                'responseSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'decision' => ['type' => 'string', 'enum' => ['BUY', 'SELL', 'HOLD']],
                        'confidence' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10],
                        'risk' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10],
                        'explanation' => ['type' => 'string'],
                    ],
                    'required' => ['decision', 'confidence', 'risk', 'explanation'],
                ],
            ],
        ];
    }
}
