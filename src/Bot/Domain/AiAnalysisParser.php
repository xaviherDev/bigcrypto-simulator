<?php

declare(strict_types=1);

namespace App\Bot\Domain;

use JsonException;

final class AiAnalysisParser
{
    /** @return array{decision: string, confidence: int, risk: int, explanation: string} */
    public function parse(string $json): array
    {
        try {
            $analysis = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new BotException('Gemini no devolvió un JSON válido.', previous: $error);
        }

        if (!is_array($analysis)) {
            throw new BotException('La respuesta de Gemini no es un objeto JSON.');
        }

        $decision = strtoupper((string) ($analysis['decision'] ?? ''));
        $confidence = filter_var($analysis['confidence'] ?? null, FILTER_VALIDATE_INT);
        $risk = filter_var($analysis['risk'] ?? null, FILTER_VALIDATE_INT);
        $explanation = trim((string) ($analysis['explanation'] ?? ''));

        if (!in_array($decision, ['BUY', 'SELL', 'HOLD'], true)) {
            throw new BotException('Gemini devolvió una decisión no permitida.');
        }

        if ($confidence === false || $confidence < 1 || $confidence > 10) {
            throw new BotException('Gemini devolvió una confianza fuera de rango.');
        }

        if ($risk === false || $risk < 1 || $risk > 10) {
            throw new BotException('Gemini devolvió un riesgo fuera de rango.');
        }

        if ($explanation === '' || mb_strlen($explanation) > 1000) {
            throw new BotException('Gemini no devolvió una justificación válida.');
        }

        return [
            'decision' => $decision,
            'confidence' => $confidence,
            'risk' => $risk,
            'explanation' => $explanation,
        ];
    }
}
