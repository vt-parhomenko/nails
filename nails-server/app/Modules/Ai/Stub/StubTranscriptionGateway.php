<?php

namespace App\Modules\Ai\Stub;

use App\Modules\Ai\Support\UsdMicros;
use App\Modules\Billing\Contracts\ModelCatalog;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;
use Laravel\Ai\Contracts\Files\TranscribableAudio;
use Laravel\Ai\Contracts\Gateway\TranscriptionGateway;
use Laravel\Ai\Contracts\Providers\TranscriptionProvider;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TranscriptionUsage;
use Laravel\Ai\Responses\TranscriptionResponse;

/**
 * Детермінована заглушка STT (AI_DRIVER=stub, лише local/testing): будь-яке аудіо → стенограма зі StubScenarios
 * (AI_STUB_TRANSCRIPT її перекриває), слова з рівномірним часом. Тривалість — з розміру аудіо (AAC 32 кбіт/с ≈ 4000 Б/с,
 * арх. 8.3), вартість — секунди × ціна моделі з каталогу; відповідь має форму відповіді OpenRouter (X-Generation-Id).
 */
final readonly class StubTranscriptionGateway implements TranscriptionGateway
{
    public function __construct(private ModelCatalog $catalog) {}

    public function generateTranscription(
        TranscriptionProvider $provider,
        string $model,
        TranscribableAudio $audio,
        ?string $language = null,
        bool $diarize = false,
        int $timeout = 30,
        array $providerOptions = [],
    ): TranscriptionResponse {
        $text = StubScenarios::load()->transcript;
        $seconds = max(1, intdiv(strlen($audio->content()), 4000));
        $words = preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $step = $seconds / max(1, count($words));
        $price = $this->catalog->model($model)?->priceAudioSecond;
        $cost = $price === null ? 0 : (UsdMicros::fromDecimal(bcmul((string) $seconds, UsdMicros::numeric($price), 12)) ?? 0);

        $body = [
            'text' => $text,
            'language' => $language ?? 'uk',
            'duration' => $seconds,
            'usage' => ['seconds' => $seconds, 'cost' => $cost / 1_000_000],
        ];

        if (($providerOptions['response_format'] ?? null) === 'verbose_json') {
            $body['words'] = array_map(fn (int $i, string $word): array => [
                'word' => $word, 'start' => round($i * $step, 3), 'end' => round(($i + 1) * $step, 3), 'confidence' => 0.99,
            ], array_keys($words), $words);
        }

        $raw = new Response(new PsrResponse(200, ['Content-Type' => 'application/json', 'X-Generation-Id' => 'stub-'.Str::uuid7()], (string) json_encode($body, JSON_UNESCAPED_UNICODE)));

        return (new TranscriptionResponse($text, collect(), new TranscriptionUsage(audioSeconds: (float) $seconds), new Meta($provider->name(), $model)))
            ->withRawResponse($raw);
    }
}
