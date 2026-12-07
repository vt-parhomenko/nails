<?php

namespace App\Modules\Ai\Bench;

use App\Modules\Ai\Data\SttCall;
use App\Modules\Ai\Exceptions\ModelChainUnavailable;
use App\Modules\Ai\Support\RequestParams;
use App\Modules\Ai\Support\SttTranscriber;
use App\Modules\Billing\Contracts\CostEstimator;
use App\Modules\Billing\Exceptions\UsageCostUnknown;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Laravel\Ai\Exceptions\InsufficientCreditsException;
use Laravel\Ai\Exceptions\InvalidApiKeyException;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Throwable;

/**
 * Прогін бенчу STT (ai:stt-bench, арх. 8.10; інструмент — задача 1.5.3, прогін і вибір — 1.5.4): кожна фраза × кожен
 * варіант × повтори через той самий SttTranscriber, що й робота (тіло запиту, параметри з каталогу, keyterms у межах
 * моделі), але без обліку тенанта: виклики йдуть ключем bench (провайдер openrouter-bench), його витрати щодня
 * переносить у system_costs openrouter:sync-key-usage (арх. 8.2). Межа прогону — $maxMicros: перед кожним викликом
 * найгірша оцінка (тривалість × ціна секунди, CostEstimator) не має вивести суму за межу, інакше прогін зупиняється.
 *
 * Без перемикання моделей і повторів: бенч міряє кожну модель окремо, тож помилка чи порожній текст рахуються як
 * нерозпізнані сутності й 100 % WER цього виклику. 401 і 402 (ключ недійсний, баланс чи ліміт ключа вичерпано)
 * зупиняють весь прогін.
 */
final readonly class SttBenchRunner
{
    public function __construct(
        private SttTranscriber $transcriber,
        private CostEstimator $estimator,
        private RequestParams $params,
    ) {}

    /**
     * Варіанти бенчу: моделі × розміри словника × мови. Модель без keyterms у каталозі дає лише варіант без словника;
     * варіанти, що після обрізання під модель збіглися (Nova-3: 100 і 500 → 100), не повторюються. Невідомі каталогу
     * моделі — у $problems.
     *
     * @param  list<string>  $models
     * @param  list<string>  $vocabulary
     * @param  list<int>  $sizes
     * @param  list<string|null>  $languages  null — без language
     * @param  list<string>  $problems
     * @return list<SttBenchConfig>
     */
    public function configs(array $models, array $vocabulary, array $sizes, array $languages, bool $modelCaps, array &$problems): array
    {
        $configs = [];
        $seen = [];

        foreach ($models as $model) {
            try {
                $parameters = $this->params->sttParameters($model);
            } catch (ModelChainUnavailable $e) {
                $problems[] = "{$model}: ".$e->getMessage();

                continue;
            }

            foreach ($sizes as $size) {
                $keyterms = in_array('keyterms', $parameters, true) ? SttTranscriber::keyterms(array_slice($vocabulary, 0, max(0, $size)), $model, $modelCaps) : [];

                foreach ($languages as $language) {
                    $key = $model.'|'.count($keyterms).'|'.($language ?? '');

                    if (isset($seen[$key])) {
                        continue;
                    }

                    $seen[$key] = true;
                    $configs[] = new SttBenchConfig($model, $size, $keyterms, $language);
                }
            }
        }

        return $configs;
    }

    /**
     * Найгірша оцінка всього прогону в мікродоларах (--dry-run і попередження про межу заздалегідь).
     *
     * @param  list<SttBenchPhrase>  $phrases
     * @param  list<SttBenchConfig>  $configs
     */
    public function estimate(array $phrases, array $configs, int $repeat): int
    {
        $total = 0;

        foreach ($configs as $config) {
            foreach ($phrases as $phrase) {
                $total += $this->estimator->stt($config->model, $phrase->durationMs) * max(1, $repeat);
            }
        }

        return $total;
    }

    /**
     * Оцінка хвилини аудіо моделі за каталогом (ціна секунди ZDR-ендпоінта × 60) у мікродоларах; null — ціни немає. Показує
     * в плані прогону, якщо ціна в каталозі підозріла: у MAI-Transcribe pricing.prompt схоже на долари за годину (арх. 19).
     */
    public function perMinute(string $model): ?int
    {
        try {
            return $this->estimator->stt($model, 60_000);
        } catch (UsageCostUnknown) {
            return null;
        }
    }

    /**
     * @param  list<SttBenchPhrase>  $phrases
     * @param  list<SttBenchConfig>  $configs
     * @param  (Closure(SttBenchCall, SttBenchConfig): void)|null  $progress
     */
    public function run(array $phrases, array $configs, string $provider, int $repeat, int $maxMicros, ?Closure $progress = null): SttBenchRun
    {
        $calls = [];
        $spent = 0;
        $stopped = null;

        foreach ($configs as $index => $config) {
            for ($round = 1; $round <= max(1, $repeat); $round++) {
                foreach ($phrases as $phrase) {
                    try {
                        $estimate = $this->estimator->stt($config->model, $phrase->durationMs);
                    } catch (UsageCostUnknown) {
                        $estimate = 0;
                    }

                    if ($spent + $estimate > $maxMicros) {
                        $stopped = 'budget';

                        break 3;
                    }

                    $call = $this->call($phrase, $config, $index, $round, $provider, $estimate);
                    $spent += $call->costMicros;
                    $calls[] = $call;

                    if ($progress !== null) {
                        $progress($call, $config);
                    }

                    if ($call->error === 'http_401' || $call->error === 'http_402') {
                        $stopped = $call->error;

                        break 3;
                    }
                }
            }
        }

        return new SttBenchRun($phrases, $configs, $calls, $spent, $maxMicros, $stopped);
    }

    private function call(SttBenchPhrase $phrase, SttBenchConfig $config, int $index, int $round, string $provider, int $estimate): SttBenchCall
    {
        $started = hrtime(true);
        $text = null;
        $error = null;
        $cost = 0;
        $estimated = false;

        try {
            $result = $this->transcriber->transcribe(new SttCall(
                audio: (string) file_get_contents($phrase->audioPath),
                mimeType: $phrase->mimeType,
                model: $config->model,
                provider: $provider,
                language: $config->language,
                keyterms: $config->keyterms,
                options: ['user' => 'stt-bench'],
                timeoutSeconds: max(15, config()->integer('ai.stt.timeout', 15)),
            ));
            $latency = $result->latencyMs;
            $text = $result->text;
            $cost = $result->costMicros ?? ($result->audioSeconds === null ? $estimate : self::estimateSeconds($this->estimator, $config->model, (float) $result->audioSeconds, $estimate));
            $estimated = $result->costMicros === null;

            if (trim($text) === '') {
                $error = 'empty';
            }
        } catch (Throwable $e) {
            $latency = intdiv(hrtime(true) - $started, 1_000_000);
            $error = self::error($e);
        }

        $hypothesis = $text ?? '';
        $words = SttMetrics::wordErrors($phrase->text, $hypothesis);
        $chars = SttMetrics::charErrors($phrase->text, $hypothesis);

        return new SttBenchCall(
            phraseId: $phrase->id,
            configIndex: $index,
            repeat: $round,
            text: $text,
            error: $error,
            latencyMs: $latency,
            costMicros: $cost,
            costEstimated: $estimated,
            entities: array_map(fn (array $entity): array => [
                'type' => $entity['type'],
                'text' => $entity['text'],
                'found' => SttMetrics::entityFound([$entity['text'], ...$entity['accept']], $hypothesis),
            ], $phrase->entities),
            wordEdits: $words['edits'],
            wordCount: $words['length'],
            charEdits: $chars['edits'],
            charCount: $chars['length'],
        );
    }

    private static function estimateSeconds(CostEstimator $estimator, string $model, float $seconds, int $fallback): int
    {
        try {
            return $estimator->stt($model, max(1, (int) round($seconds * 1000)));
        } catch (UsageCostUnknown) {
            return $fallback;
        }
    }

    /** Коротка причина помилки для звіту: http_<код>, timeout_or_connection, not_routable або клас винятку. */
    public static function error(Throwable $e): string
    {
        return match (true) {
            $e instanceof InvalidApiKeyException => 'http_401',
            $e instanceof InsufficientCreditsException => 'http_402',
            $e instanceof ProviderConnectionException => 'timeout_or_connection',
            $e instanceof ModelChainUnavailable => 'not_routable',
            $e instanceof RequestException => 'http_'.$e->response->status(),
            $e->getPrevious() instanceof RequestException => 'http_'.$e->getPrevious()->response->status(),
            $e instanceof ConnectionException, $e->getPrevious() instanceof ConnectionException => 'timeout_or_connection',
            default => class_basename($e),
        };
    }
}
