<?php

namespace App\Modules\Ai\Console;

use App\Modules\Ai\Bench\SttBenchCall;
use App\Modules\Ai\Bench\SttBenchConfig;
use App\Modules\Ai\Bench\SttBenchDataset;
use App\Modules\Ai\Bench\SttBenchRunner;
use App\Modules\Ai\Support\AiDriver;
use App\Modules\Ai\Support\UsdMicros;
use App\Modules\Ai\Support\VocabularyBuilder;
use App\Platform\Tenancy\Contracts\TenantSlugResolver;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * ai:stt-bench — бенч STT на фразах майстра (арх. 8.10; інструмент — задача 1.5.3, прогін і вибір моделі — 1.5.4).
 *
 * Набір (docs/stt-bench.md) — каталог ai.bench.dataset (storage/app/private/stt-bench, не в git): phrases.jsonl з
 * еталонами й сутностями, аудіо, необов'язковий vocabulary.txt. Варіанти — моделі (ai.stt.models і ai.stt.bench_models)
 * × словник 0/100/500 × з language: uk і без; запит — той самий SttTranscriber, що й у роботі. Ключ — bench
 * (OPENROUTER_BENCH_API_KEY, провайдер openrouter-bench), стеля прогону — --max-usd (ai.bench.max_usd); витрати ключа
 * потрапляють у system_costs через openrouter:sync-key-usage. Звіт — JSON (усі виклики з текстами: ПД) і Markdown у
 * <набір>/reports/. --stub (лише local/testing) проганяє набір через заглушку: перевірка набору й самого інструмента,
 * метрики тоді нічого не означають.
 */
final class SttBenchCommand extends Command
{
    protected $signature = 'ai:stt-bench
        {--dataset= : Каталог набору (типово storage/app/private/stt-bench)}
        {--models= : Моделі через кому (типово ai.stt.models і ai.stt.bench_models)}
        {--keyterms= : Розміри словника через кому (типово 0,100,500)}
        {--language= : Варіанти мови через кому: uk, auto (типово обидва)}
        {--repeat=1 : Скільки разів прогнати кожен варіант}
        {--max-usd= : Стеля витрат прогону в доларах (типово ai.bench.max_usd)}
        {--tenant= : Slug тенанта, з якого взяти словник, якщо в наборі немає vocabulary.txt}
        {--limit= : Лише перші N фраз}
        {--no-model-caps : Надсилати словник без обмеження моделі (Nova-3 — понад 100 термінів)}
        {--stub : Заглушка замість OpenRouter (лише local і testing)}
        {--dry-run : Перевірити набір, показати варіанти й оцінку вартості без викликів}
        {--init : Дописати в phrases.jsonl заготовки для аудіо з каталогу}';

    protected $description = 'Benchmark speech recognition models on the recorded master phrases';

    public function handle(SttBenchRunner $runner, VocabularyBuilder $vocabularies, TenantSlugResolver $slugs): int
    {
        $directory = (string) ($this->option('dataset') ?: config()->string('ai.bench.dataset'));

        if ($this->option('init')) {
            $added = SttBenchDataset::init($directory);
            $this->info((string) __('ai.bench.init', ['count' => count($added), 'file' => $directory.'/'.SttBenchDataset::PHRASES]));

            return self::SUCCESS;
        }

        $dataset = SttBenchDataset::load($directory);

        foreach ($dataset->warnings as $warning) {
            $this->warn($warning);
        }

        foreach ($dataset->errors as $error) {
            $this->error($error);
        }

        if ($dataset->errors !== []) {
            return self::FAILURE;
        }

        $phrases = $dataset->phrases;
        $limit = $this->option('limit');

        if (is_numeric($limit) && (int) $limit > 0) {
            $phrases = array_slice($phrases, 0, (int) $limit);
        }

        [$vocabulary, $source] = $this->vocabulary($dataset, $vocabularies, $slugs);

        if ($vocabulary === null) {
            return self::FAILURE;
        }

        $problems = [];
        $configs = $runner->configs(
            models: $this->list('models', array_merge((array) config('ai.stt.models'), (array) config('ai.stt.bench_models'))),
            vocabulary: $vocabulary,
            sizes: array_map('intval', $this->list('keyterms', (array) config('ai.bench.keyterms'))),
            languages: array_map(fn (string $language): ?string => $language === 'auto' ? null : $language, $this->list('language', (array) config('ai.bench.languages'))),
            modelCaps: ! $this->option('no-model-caps'),
            problems: $problems,
        );

        foreach ($problems as $problem) {
            $this->error($problem);
        }

        if ($configs === []) {
            $this->error((string) __('ai.bench.no_configs'));

            return self::FAILURE;
        }

        $repeat = max(1, (int) $this->option('repeat'));
        $max = UsdMicros::fromDecimal((string) ($this->option('max-usd') ?: config()->string('ai.bench.max_usd', '2'))) ?? 0;
        $estimate = $runner->estimate($phrases, $configs, $repeat);

        $this->info((string) __('ai.bench.plan', [
            'phrases' => count($phrases),
            'configs' => count($configs),
            'repeat' => $repeat,
            'calls' => count($phrases) * count($configs) * $repeat,
            'vocabulary' => count($vocabulary),
            'source' => $source,
            'estimate' => UsdMicros::toDecimal($estimate),
            'max' => UsdMicros::toDecimal($max),
        ]));

        foreach ($configs as $config) {
            $this->line('  '.$config->label());
        }

        foreach (array_values(array_unique(array_map(fn (SttBenchConfig $config): string => $config->model, $configs))) as $model) {
            $perMinute = $runner->perMinute($model);
            $this->line((string) __('ai.bench.price', ['model' => $model, 'usd' => $perMinute === null ? '?' : UsdMicros::toDecimal($perMinute)]));
        }

        if ($estimate > $max) {
            $this->warn((string) __('ai.bench.over_budget'));
        }

        if ($this->option('dry-run')) {
            return self::SUCCESS;
        }

        $provider = $this->provider();

        if ($provider === null) {
            return self::FAILURE;
        }

        $run = $runner->run($phrases, $configs, $provider, $repeat, $max, function (SttBenchCall $call, SttBenchConfig $config): void {
            $this->output->write($call->ok() ? '.' : 'E');
        });
        $this->newLine();

        $meta = [
            'started_at' => CarbonImmutable::now()->toIso8601String(),
            'provider' => $provider,
            'dataset' => $directory,
            'vocabulary_source' => $source,
            'vocabulary_size' => count($vocabulary),
            'repeat' => $repeat,
            'model_caps' => ! $this->option('no-model-caps'),
        ];
        $reports = $directory.'/reports';

        if (! is_dir($reports)) {
            mkdir($reports, 0o770, true);
        }

        $name = $reports.'/stt-bench-'.CarbonImmutable::now()->format('Ymd-His');
        file_put_contents("{$name}.json", json_encode($run->toArray($meta), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
        file_put_contents("{$name}.md", $run->toMarkdown($meta));

        $this->table(
            ['Варіант', 'Помилки сутностей', 'WER', 'CER', 'p50, мс', 'p95, мс', 'Вартість, $', 'Збої'],
            array_map(fn (array $row): array => [
                $row['label'],
                $row['entity_error_rate'] === null ? '—' : number_format($row['entity_error_rate'] * 100, 1).' %',
                $row['wer'] === null ? '—' : number_format($row['wer'] * 100, 1).' %',
                $row['cer'] === null ? '—' : number_format($row['cer'] * 100, 1).' %',
                $row['latency_p50_ms'] ?? '—',
                $row['latency_p95_ms'] ?? '—',
                $row['cost_usd'].($row['cost_estimated'] ? '*' : ''),
                array_sum($row['failures']),
            ], $run->summary()),
        );

        if ($run->stopped !== null) {
            $this->warn((string) __('ai.bench.stopped', ['reason' => $run->stopped]));
        }

        $this->info((string) __('ai.bench.done', ['spent' => UsdMicros::toDecimal($run->spentMicros), 'json' => "{$name}.json", 'md' => "{$name}.md"]));

        return $run->stopped === null || $run->stopped === 'budget' ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Словник: vocabulary.txt набору → словник тенанта (--tenant) → лише доменний список.
     *
     * @return array{list<string>|null, string}
     */
    private function vocabulary(SttBenchDataset $dataset, VocabularyBuilder $vocabularies, TenantSlugResolver $slugs): array
    {
        if ($dataset->vocabulary !== null) {
            return [$dataset->vocabulary, SttBenchDataset::VOCABULARY];
        }

        $slug = $this->option('tenant');

        if (is_string($slug) && $slug !== '') {
            $tenant = $slugs->resolve($slug)?->tenantId;

            if ($tenant === null) {
                $this->error((string) __('ai.bench.unknown_tenant', ['slug' => $slug]));

                return [null, ''];
            }

            return [$vocabularies->forTenant($tenant), "tenant {$slug}"];
        }

        $this->warn((string) __('ai.bench.domain_only'));

        return [VocabularyBuilder::domainTerms(), 'domain'];
    }

    private function provider(): ?string
    {
        if ($this->option('stub')) {
            if (! app()->environment('local', 'testing')) {
                $this->error((string) __('ai.stub.local_only'));

                return null;
            }

            $this->warn((string) __('ai.bench.stub'));

            return AiDriver::STUB;
        }

        $key = config('ai.providers.openrouter-bench.key');

        if (! is_string($key) || $key === '') {
            $this->error((string) __('ai.bench.no_key'));

            return null;
        }

        return 'openrouter-bench';
    }

    /**
     * @param  array<mixed>  $default
     * @return list<string>
     */
    private function list(string $option, array $default): array
    {
        $value = $this->option($option);
        $items = is_string($value) && trim($value) !== '' ? explode(',', $value) : array_map('strval', $default);

        return array_values(array_unique(array_filter(array_map('trim', $items), fn (string $item): bool => $item !== '')));
    }
}
