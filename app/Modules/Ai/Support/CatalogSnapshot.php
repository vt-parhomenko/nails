<?php

namespace App\Modules\Ai\Support;

use App\Modules\Ai\Enums\AiRole;
use App\Modules\Billing\Data\AiModelInfo;
use App\Modules\Billing\Enums\AiModelKind;
use InvalidArgumentException;

/**
 * Знімок каталогу OpenRouter для моделей з config/ai.php (resources/ai/catalog-snapshot.json): рядки ai_models у формі
 * AiModelInfo. На ньому ai:check-model-params валить CI, коли ланцюжок ролі перестає проходити (арх. 8.2), а dev без
 * інтернету отримує ціни для оцінки витрат (ai:catalog-snapshot --load). Оновлюється ai:catalog-snapshot після
 * openrouter:sync-models.
 */
final class CatalogSnapshot
{
    /**
     * Усі моделі, які згадує конфіг: ланцюжки ролей, STT і кандидати бенчу.
     *
     * @return list<string>
     */
    public static function configuredModels(): array
    {
        $models = [];

        foreach (AiRole::cases() as $role) {
            array_push($models, ...ModelChains::configured($role));
        }

        array_push($models, ...array_map('strval', (array) config('ai.stt.models')), ...array_map('strval', (array) config('ai.stt.bench_models')));

        return array_values(array_unique($models));
    }

    public static function read(string $path): ArrayModelCatalog
    {
        $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        if (! is_array($data) || ! is_array($data['models'] ?? null)) {
            throw new InvalidArgumentException("Not a catalog snapshot: [{$path}].");
        }

        $models = [];

        foreach ($data['models'] as $row) {
            if (! is_array($row)) {
                continue;
            }

            $models[] = new AiModelInfo(
                modelId: (string) $row['model_id'],
                kind: AiModelKind::from((string) $row['kind']),
                name: (string) ($row['name'] ?? $row['model_id']),
                pricePrompt: self::decimal($row['price_prompt'] ?? null),
                priceCompletion: self::decimal($row['price_completion'] ?? null),
                priceRequest: self::decimal($row['price_request'] ?? null),
                priceCacheRead: self::decimal($row['price_cache_read'] ?? null),
                priceAudioSecond: self::decimal($row['price_audio_second'] ?? null),
                pricing: is_array($row['pricing'] ?? null) ? $row['pricing'] : [],
                contextLength: is_int($row['context_length'] ?? null) ? $row['context_length'] : null,
                supportedParameters: array_values(array_map('strval', (array) ($row['supported_parameters'] ?? []))),
                zdrEndpoints: array_values((array) ($row['zdr_endpoints'] ?? [])),
            );
        }

        return new ArrayModelCatalog($models);
    }

    /**
     * @param  list<AiModelInfo>  $models
     */
    public static function write(string $path, array $models, string $generatedAt): void
    {
        $rows = array_map(fn (AiModelInfo $model): array => [
            'model_id' => $model->modelId,
            'kind' => $model->kind->value,
            'name' => $model->name,
            'price_prompt' => $model->pricePrompt,
            'price_completion' => $model->priceCompletion,
            'price_request' => $model->priceRequest,
            'price_cache_read' => $model->priceCacheRead,
            'price_audio_second' => $model->priceAudioSecond,
            'pricing' => (object) $model->pricing,
            'context_length' => $model->contextLength,
            'supported_parameters' => $model->supportedParameters,
            'zdr_endpoints' => $model->zdrEndpoints,
        ], $models);

        usort($rows, fn (array $a, array $b): int => strcmp($a['model_id'], $b['model_id']));

        file_put_contents($path, json_encode([
            '_comment' => 'Знімок каталогу OpenRouter для моделей config/ai.php (ai:catalog-snapshot після openrouter:sync-models). Не редагувати вручну.',
            'generated_at' => $generatedAt,
            'models' => $rows,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n");
    }

    private static function decimal(mixed $value): ?string
    {
        return is_string($value) || is_int($value) ? (string) $value : null;
    }
}
