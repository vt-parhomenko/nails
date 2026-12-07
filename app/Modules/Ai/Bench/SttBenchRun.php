<?php

namespace App\Modules\Ai\Bench;

use App\Modules\Ai\Support\UsdMicros;

/**
 * Результат прогону бенчу STT: підсумок кожного варіанта (арх. 8.10 «Метрики STT») і всі виклики.
 *
 * Метрики варіанта:
 * - entity_error_rate — частка нерозпізнаних сутностей (основна метрика; помилка чи порожній текст — усі сутності
 *   виклику нерозпізнані), також за типами;
 * - phrase_entity_accuracy — частка викликів, де розпізнано всі сутності фрази (без сутностей — не рахуються);
 * - wer, cer — сумарні правки / сумарна довжина еталонів (помилковий виклик — 100 %);
 * - latency p50/p95 — лише успішні виклики; cost — сума usage.cost (без нього — оцінка), за хвилину аудіо;
 * - failures — помилки й порожні тексти за видами.
 * Порядок у звіті: помилки сутностей, WER, вартість (правило вибору — план 1.5.4, арх. 8.3).
 */
final readonly class SttBenchRun
{
    /**
     * @param  list<SttBenchPhrase>  $phrases
     * @param  list<SttBenchConfig>  $configs
     * @param  list<SttBenchCall>  $calls
     * @param  string|null  $stopped  null — пройдено все; budget — межа прогону; http_401 / http_402 — ключ
     */
    public function __construct(
        public array $phrases,
        public array $configs,
        public array $calls,
        public int $spentMicros,
        public int $maxMicros,
        public ?string $stopped,
    ) {}

    /**
     * Підсумки варіантів, кращі першими.
     *
     * @return list<array{config: int, label: string, model: string, keyterms: int, language: string, calls: int, failures: array<string, int>, entities: int, entity_errors: int, entity_error_rate: float|null, entity_errors_by_type: array<string, array{total: int, missed: int}>, phrase_entity_accuracy: float|null, wer: float|null, cer: float|null, latency_p50_ms: int|null, latency_p95_ms: int|null, cost_micros: int, cost_usd: string, cost_per_audio_minute_usd: string|null, cost_estimated: bool}>
     */
    public function summary(): array
    {
        $durations = [];

        foreach ($this->phrases as $phrase) {
            $durations[$phrase->id] = $phrase->durationMs;
        }

        $rows = [];

        foreach ($this->configs as $index => $config) {
            $calls = array_values(array_filter($this->calls, fn (SttBenchCall $call): bool => $call->configIndex === $index));

            if ($calls === []) {
                continue;
            }

            $failures = [];
            $entities = 0;
            $missed = 0;
            $byType = [];
            $phrasesWithEntities = 0;
            $phrasesAllFound = 0;
            $wordEdits = $wordCount = $charEdits = $charCount = 0;
            $latencies = [];
            $cost = 0;
            $audioMs = 0;
            $estimated = false;

            foreach ($calls as $call) {
                if ($call->error !== null) {
                    $failures[$call->error] = ($failures[$call->error] ?? 0) + 1;
                } else {
                    $latencies[] = $call->latencyMs;
                }

                foreach ($call->entities as $entity) {
                    $entities++;
                    $byType[$entity['type']] ??= ['total' => 0, 'missed' => 0];
                    $byType[$entity['type']]['total']++;

                    if (! $entity['found']) {
                        $missed++;
                        $byType[$entity['type']]['missed']++;
                    }
                }

                if ($call->entities !== []) {
                    $phrasesWithEntities++;
                    $phrasesAllFound += array_filter($call->entities, fn (array $e): bool => ! $e['found']) === [] ? 1 : 0;
                }

                $wordEdits += $call->wordEdits;
                $wordCount += $call->wordCount;
                $charEdits += $call->charEdits;
                $charCount += $call->charCount;
                $cost += $call->costMicros;
                $audioMs += $durations[$call->phraseId] ?? 0;
                $estimated = $estimated || $call->costEstimated;
            }

            ksort($byType);
            ksort($failures);

            $rows[] = [
                'config' => $index,
                'label' => $config->label(),
                'model' => $config->model,
                'keyterms' => count($config->keyterms),
                'language' => $config->language ?? 'auto',
                'calls' => count($calls),
                'failures' => $failures,
                'entities' => $entities,
                'entity_errors' => $missed,
                'entity_error_rate' => $entities === 0 ? null : round($missed / $entities, 4),
                'entity_errors_by_type' => $byType,
                'phrase_entity_accuracy' => $phrasesWithEntities === 0 ? null : round($phrasesAllFound / $phrasesWithEntities, 4),
                'wer' => $wordCount === 0 ? null : round($wordEdits / $wordCount, 4),
                'cer' => $charCount === 0 ? null : round($charEdits / $charCount, 4),
                'latency_p50_ms' => SttMetrics::percentile($latencies, 50),
                'latency_p95_ms' => SttMetrics::percentile($latencies, 95),
                'cost_micros' => $cost,
                'cost_usd' => UsdMicros::toDecimal($cost),
                'cost_per_audio_minute_usd' => $audioMs === 0 ? null : UsdMicros::toDecimal(intdiv($cost * 60_000, $audioMs)),
                'cost_estimated' => $estimated,
            ];
        }

        usort($rows, fn (array $a, array $b): int => [$a['entity_error_rate'] ?? 1.0, $a['wer'] ?? 1.0, $a['cost_micros']] <=> [$b['entity_error_rate'] ?? 1.0, $b['wer'] ?? 1.0, $b['cost_micros']]);

        return $rows;
    }

    /**
     * Повний звіт (JSON): підсумки, кожен виклик з розпізнаним текстом (ПД — лише в приватному сховищі).
     *
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    public function toArray(array $meta): array
    {
        return [
            ...$meta,
            'spent_usd' => UsdMicros::toDecimal($this->spentMicros),
            'max_usd' => UsdMicros::toDecimal($this->maxMicros),
            'stopped' => $this->stopped,
            'phrases' => count($this->phrases),
            'configs' => array_map(fn (SttBenchConfig $config): array => [
                'model' => $config->model,
                'keyterms_requested' => $config->requestedKeyterms,
                'keyterms_sent' => count($config->keyterms),
                'language' => $config->language ?? 'auto',
            ], $this->configs),
            'summary' => $this->summary(),
            'calls' => array_map(fn (SttBenchCall $call): array => [
                'phrase' => $call->phraseId,
                'config' => $call->configIndex,
                'repeat' => $call->repeat,
                'text' => $call->text,
                'error' => $call->error,
                'latency_ms' => $call->latencyMs,
                'cost_usd' => UsdMicros::toDecimal($call->costMicros),
                'cost_estimated' => $call->costEstimated,
                'entities' => $call->entities,
                'word_edits' => $call->wordEdits,
                'words' => $call->wordCount,
            ], $this->calls),
        ];
    }

    /**
     * Короткий звіт Markdown — для рішення 1.5.4 (арх. 8.3) і читання людиною.
     *
     * @param  array<string, mixed>  $meta
     */
    public function toMarkdown(array $meta): string
    {
        $percent = fn (?float $value): string => $value === null ? '—' : number_format($value * 100, 1, ',', '').' %';
        $lines = [
            '# Бенч STT',
            '',
            sprintf('Набір: %d фраз. Провайдер: %s. Витрачено $%s з $%s.%s', count($this->phrases), (string) ($meta['provider'] ?? '?'),
                UsdMicros::toDecimal($this->spentMicros), UsdMicros::toDecimal($this->maxMicros),
                $this->stopped === null ? '' : " **Зупинено: {$this->stopped}** — частина варіантів не пройдена."),
            '',
            '| Модель | keyterms | Мова | Помилки сутностей | Фрази без помилок сутностей | WER | CER | p50 | p95 | Вартість | $/хв | Збої |',
            '|---|---|---|---|---|---|---|---|---|---|---|---|',
        ];

        foreach ($this->summary() as $row) {
            $failures = $row['failures'] === [] ? '—' : implode(', ', array_map(fn (string $kind, int $count): string => "{$kind} × {$count}", array_keys($row['failures']), $row['failures']));
            $lines[] = sprintf(
                '| %s | %d | %s | %s (%d з %d) | %s | %s | %s | %s | %s | $%s%s | %s | %s |',
                $row['model'], $row['keyterms'], $row['language'],
                $percent($row['entity_error_rate']), $row['entity_errors'], $row['entities'],
                $percent($row['phrase_entity_accuracy']), $percent($row['wer']), $percent($row['cer']),
                $row['latency_p50_ms'] === null ? '—' : $row['latency_p50_ms'].' мс',
                $row['latency_p95_ms'] === null ? '—' : $row['latency_p95_ms'].' мс',
                $row['cost_usd'], $row['cost_estimated'] ? ' (оцінка)' : '',
                $row['cost_per_audio_minute_usd'] === null ? '—' : '$'.$row['cost_per_audio_minute_usd'],
                $failures,
            );
        }

        $lines[] = '';
        $lines[] = 'Помилки сутностей за типами (нерозпізнано / усього):';
        $lines[] = '';

        foreach ($this->summary() as $row) {
            $types = implode(', ', array_map(fn (string $type, array $counts): string => "{$type} {$counts['missed']}/{$counts['total']}", array_keys($row['entity_errors_by_type']), $row['entity_errors_by_type']));
            $lines[] = "- {$row['label']}: ".($types === '' ? '—' : $types);
        }

        return implode("\n", $lines)."\n";
    }
}
