<?php

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Data\AiModelInfo;
use App\Modules\Billing\Enums\AiModelKind;
use Illuminate\Http\Client\Factory as HttpFactory;
use RuntimeException;

/**
 * Відкритий каталог моделей OpenRouter для openrouter:sync-models (арх. 8.2): три запити без ключа —
 * GET /models (мовні моделі: ціни за токен, supported_parameters), GET /audio/transcriptions/models (моделі STT) і
 * GET /endpoints/zdr (усі ZDR-ендпоінти: провайдер, тег, ціни, supported_parameters, safety_retention). Поштучні
 * /models/{id}/endpoints не потрібні: ZDR-ендпоінти кожної моделі є в /endpoints/zdr. Ціна STT — pricing.prompt її
 * ZDR-ендпоінта (долари за секунду; перевірено 06.12.2026: Scribe v2 — 0.0000611 $/с ≈ 0.0037 $/хв).
 *
 * Задача 1.5.2: safety_retention ендпоінта зберігається (з налаштуванням акаунта «лише ZDR» такі ендпоінти недоступні,
 * арх. 8.2), а параметри STT-ендпоінта беруться з endpoints[] каталогу STT за тегом (у /endpoints/zdr у STT вони
 * порожні): за ними RequestParams вирішує, що надсилати кожній моделі STT.
 *
 * Запити з ключем (/generation, /key, Management API /keys) — AdminClient задачі 1.5.2.
 */
final readonly class OpenRouterCatalog
{
    public function __construct(private HttpFactory $http, private string $baseUrl) {}

    /**
     * @return list<AiModelInfo>
     *
     * @throws RuntimeException OpenRouter недоступний чи відповів не так, як очікувалося
     */
    public function fetch(): array
    {
        $zdr = $this->zdrEndpoints($this->get('/endpoints/zdr'));
        $models = [];

        foreach ($this->get('/models') as $model) {
            $id = self::id($model['id'] ?? null);

            if ($id === null) {
                continue;
            }

            $pricing = is_array($model['pricing'] ?? null) ? $model['pricing'] : [];
            $models[$id] = new AiModelInfo(
                modelId: $id,
                kind: AiModelKind::Llm,
                name: self::name($model['name'] ?? null, $id),
                pricePrompt: Decimal::fromJson($pricing['prompt'] ?? null),
                priceCompletion: Decimal::fromJson($pricing['completion'] ?? null),
                priceRequest: Decimal::fromJson($pricing['request'] ?? null),
                priceCacheRead: Decimal::fromJson($pricing['input_cache_read'] ?? null),
                priceAudioSecond: null,
                pricing: $pricing,
                contextLength: is_int($model['context_length'] ?? null) ? $model['context_length'] : null,
                supportedParameters: self::strings($model['supported_parameters'] ?? []),
                zdrEndpoints: $zdr[$id] ?? [],
            );
        }

        foreach ($this->get('/audio/transcriptions/models') as $model) {
            $id = self::id($model['id'] ?? null);

            if ($id === null) {
                continue;
            }

            $parameters = self::sttParameters($model['output_modalities'] ?? []);
            $byTag = [];

            foreach ((array) ($model['endpoints'] ?? []) as $endpoint) {
                if (is_array($endpoint) && is_string($endpoint['provider_slug'] ?? null)) {
                    $byTag[$endpoint['provider_slug']] = self::sttParameters($endpoint['output_modalities'] ?? []);
                }
            }

            $endpoints = array_map(
                fn (array $endpoint): array => ['supported_parameters' => $byTag[$endpoint['tag']] ?? $parameters] + $endpoint,
                $zdr[$id] ?? [],
            );
            $prices = array_filter(array_map(fn (array $endpoint): ?string => $endpoint['price_prompt'], $endpoints));

            $models[$id] = new AiModelInfo(
                modelId: $id,
                kind: AiModelKind::Stt,
                name: self::name($model['name'] ?? null, $id),
                pricePrompt: null,
                priceCompletion: null,
                priceRequest: null,
                priceCacheRead: null,
                priceAudioSecond: $prices === [] ? null : Decimal::max(array_values($prices)),
                pricing: [],
                contextLength: null,
                supportedParameters: $parameters,
                zdrEndpoints: $endpoints,
            );
        }

        return array_values($models);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function get(string $path): array
    {
        $response = $this->http->acceptJson()->connectTimeout(5)->timeout(30)->retry(2, 1000, throw: false)->get($this->baseUrl.$path);
        $data = $response->successful() ? $response->json('data') : null;

        if (! is_array($data) || ! array_is_list($data)) {
            throw new RuntimeException("OpenRouter {$path} answered HTTP {$response->status()} without a data list.");
        }

        return array_values(array_filter($data, 'is_array'));
    }

    /**
     * ZDR-ендпоінти за моделлю.
     *
     * @param  list<array<string, mixed>>  $endpoints
     * @return array<string, list<array{provider: string, tag: string, supported_parameters: list<string>, price_prompt: ?string, price_completion: ?string, context_length: ?int, safety_retention: bool}>>
     */
    private function zdrEndpoints(array $endpoints): array
    {
        $byModel = [];

        foreach ($endpoints as $endpoint) {
            $id = self::id($endpoint['model_id'] ?? null);

            if ($id === null) {
                continue;
            }

            $pricing = is_array($endpoint['pricing'] ?? null) ? $endpoint['pricing'] : [];
            $byModel[$id][] = [
                'provider' => is_string($endpoint['provider_name'] ?? null) ? $endpoint['provider_name'] : '',
                'tag' => is_string($endpoint['tag'] ?? null) ? $endpoint['tag'] : '',
                'supported_parameters' => self::strings($endpoint['supported_parameters'] ?? []),
                'price_prompt' => Decimal::fromJson($pricing['prompt'] ?? null),
                'price_completion' => Decimal::fromJson($pricing['completion'] ?? null),
                'context_length' => is_int($endpoint['context_length'] ?? null) ? $endpoint['context_length'] : null,
                // Немає поля — вважаємо, що ендпоінт зберігає підозрілі запити: з «лише ZDR» його не обиратимуть.
                'safety_retention' => ($endpoint['safety_retention'] ?? true) !== false,
            ];
        }

        return $byModel;
    }

    /**
     * Назви параметрів STT з output_modalities[].supported_parameters (response_format, timestamp_granularities, diarize,
     * keyterms). language і prompt OpenRouter нормалізує для всіх моделей, у переліку їх немає.
     *
     * @return list<string>
     */
    private static function sttParameters(mixed $modalities): array
    {
        $parameters = [];

        foreach ((array) $modalities as $modality) {
            if (is_array($modality) && is_array($modality['supported_parameters'] ?? null)) {
                array_push($parameters, ...array_map('strval', array_keys($modality['supported_parameters'])));
            }
        }

        return array_values(array_unique($parameters));
    }

    private static function id(mixed $value): ?string
    {
        return is_string($value) && strlen($value) >= 3 && strlen($value) <= 200 && trim($value) === $value ? $value : null;
    }

    private static function name(mixed $value, string $id): string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : $id;
    }

    /**
     * @return list<string>
     */
    private static function strings(mixed $values): array
    {
        return is_array($values) ? array_values(array_unique(array_filter($values, 'is_string'))) : [];
    }
}
