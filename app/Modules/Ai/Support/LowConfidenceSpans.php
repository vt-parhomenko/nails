<?php

namespace App\Modules\Ai\Support;

/**
 * Ділянки розпізнаного тексту з низькою впевненістю моделі (voice_inputs.low_confidence_spans, арх. 4.8): сусідні слова
 * з confidence нижче ai.stt.low_confidence_threshold зливаються в одну ділянку. Застосунок підсвічує їх біля кнопки
 * «Виправити» (1.6); датасет виправлень (арх. 8.10) показує, де модель вагалася. Слова без confidence (Nova-3 через
 * OpenRouter може їх не віддавати) ділянок не дають.
 */
final class LowConfidenceSpans
{
    /**
     * @param  list<array{word: string, start: float, end: float, confidence: float|null}>  $words
     * @return list<array{from: int, to: int, text: string, start: float, end: float, confidence: float}>
     */
    public static function of(array $words, ?float $threshold = null): array
    {
        $threshold ??= (float) config('ai.stt.low_confidence_threshold', 0.6);
        $spans = [];
        $current = null;

        foreach ($words as $index => $word) {
            $low = $word['confidence'] !== null && $word['confidence'] < $threshold;

            if (! $low) {
                if ($current !== null) {
                    $spans[] = $current;
                    $current = null;
                }

                continue;
            }

            $confidence = (float) $word['confidence'];

            if ($current === null) {
                $current = ['from' => $index, 'to' => $index, 'text' => $word['word'], 'start' => $word['start'], 'end' => $word['end'], 'confidence' => $confidence];

                continue;
            }

            $current['to'] = $index;
            $current['text'] .= ' '.$word['word'];
            $current['end'] = $word['end'];
            $current['confidence'] = min($current['confidence'], $confidence);
        }

        if ($current !== null) {
            $spans[] = $current;
        }

        return $spans;
    }
}
