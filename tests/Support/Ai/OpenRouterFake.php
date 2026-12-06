<?php

namespace Tests\Support\Ai;

use App\Modules\Ai\Support\CatalogSnapshot;
use App\Modules\Billing\Actions\SyncAiModels;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Database\Connection;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Фейковий транспорт OpenRouter для тестів шлюзу (задача 1.5.2): відповіді складено за документацією OpenRouter
 * (openrouter.ai/docs, 07.12.2026) — chat completions (ChatResult з usage.cost, tool_calls, model фактичної моделі),
 * /audio/transcriptions (STTResponse з words, usage.seconds і usage.cost, заголовок X-Generation-Id), помилки
 * {error: {code, message}}, /generation, /key і /keys/{hash}. Ключа OpenRouter ще немає (Z5): живими відповідями
 * ці форми не звірено — перевірка в 1.1.S2 (docs/spike-1.1.S2.md).
 */
final class OpenRouterFake
{
    public const string BASE = 'https://openrouter.ai/api/v1';

    /** Каталог моделей config/ai.php зі знімка (ціни для CostEstimator) — у ai_models тестової БД. */
    public static function catalog(): void
    {
        $models = CatalogSnapshot::read(config()->string('ai.catalog_snapshot'))->all();
        DB::connection(TenantDb::CONNECTION)->transaction(fn (Connection $db) => app(SyncAiModels::class)->handle($db, $models, CarbonImmutable::now()));
    }

    public static function swap(): void
    {
        Http::swap(new HttpFactory);
        Http::preventStrayRequests();
    }

    /**
     * Відповідь chat completions (ChatResult).
     *
     * @param  list<array{name: string, arguments: array<string, mixed>}>  $toolCalls
     * @return array<string, mixed>
     */
    public static function completion(
        string $content = '',
        array $toolCalls = [],
        string $model = 'anthropic/claude-haiku-5.5',
        int|float|null $cost = 0.000412,
        ?string $id = null,
        int $promptTokens = 1200,
        int $completionTokens = 80,
        string $provider = 'Google',
    ): array {
        $usage = [
            'prompt_tokens' => $promptTokens,
            'completion_tokens' => $completionTokens,
            'total_tokens' => $promptTokens + $completionTokens,
            'prompt_tokens_details' => ['cached_tokens' => 900],
            'completion_tokens_details' => ['reasoning_tokens' => 20],
            'is_byok' => false,
        ];

        if ($cost !== null) {
            $usage['cost'] = $cost;
            $usage['cost_details'] = ['upstream_inference_cost' => null];
        }

        return [
            'id' => $id ?? 'gen-'.Str::random(24),
            'provider' => $provider,
            'model' => $model,
            'object' => 'chat.completion',
            'created' => 1_765_000_000,
            'system_fingerprint' => null,
            'choices' => [[
                'index' => 0,
                'finish_reason' => $toolCalls === [] ? 'stop' : 'tool_calls',
                'native_finish_reason' => $toolCalls === [] ? 'end_turn' : 'tool_use',
                'message' => [
                    'role' => 'assistant',
                    'content' => $content,
                    'tool_calls' => array_map(fn (array $call, int $i): array => [
                        'id' => 'call_'.($i + 1),
                        'type' => 'function',
                        'function' => ['name' => $call['name'], 'arguments' => json_encode($call['arguments'], JSON_UNESCAPED_UNICODE)],
                    ], $toolCalls, array_keys($toolCalls)),
                ],
            ]],
            'usage' => $usage,
        ];
    }

    /**
     * Відповідь /audio/transcriptions (STTResponse, verbose_json).
     *
     * @return array<string, mixed>
     */
    public static function transcription(string $text, int|float|null $cost = 0.000367, float $seconds = 6.0, bool $words = true): array
    {
        $body = ['text' => $text, 'language' => 'uk', 'duration' => $seconds, 'usage' => ['seconds' => $seconds]];

        if ($cost !== null) {
            $body['usage']['cost'] = $cost;
        }

        if ($words) {
            $tokens = preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $body['words'] = array_map(fn (string $word, int $i): array => [
                'word' => $word, 'start' => $i * 0.5, 'end' => $i * 0.5 + 0.4, 'type' => 'word', 'confidence' => 0.93,
            ], $tokens, array_keys($tokens));
            $body['words'][] = ['word' => '(сміх)', 'start' => 5.0, 'end' => 5.5, 'type' => 'audio_event'];
        }

        return $body;
    }

    public static function sttResponse(array $body, ?string $generationId = null): PromiseInterface
    {
        return Http::response($body, 200, ['X-Generation-Id' => $generationId ?? 'gen-'.Str::random(24)]);
    }

    /** Помилка OpenRouter у форматі {error: {code, message}}. */
    public static function error(int $status, string $message = 'Provider returned error'): PromiseInterface
    {
        return Http::response(['error' => ['code' => $status, 'message' => $message, 'metadata' => null]], $status);
    }

    /**
     * Тіла надісланих запитів на шлях (chat/completions, audio/transcriptions…).
     *
     * @return Collection<int, array<string, mixed>>
     */
    public static function sent(string $path): Collection
    {
        return Http::recorded(fn (Request $request): bool => str_starts_with($request->url(), self::BASE.'/'.$path))
            ->map(fn (array $pair): array => (array) json_decode($pair[0]->body(), true))
            ->values();
    }
}
