<?php

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Contracts\CostEstimator;
use App\Modules\Billing\Contracts\ModelCatalog;
use App\Modules\Billing\Data\AiModelInfo;
use App\Modules\Billing\Enums\AiModelKind;
use App\Modules\Billing\Enums\ProviderPriceUnit;
use App\Modules\Billing\Exceptions\UsageCostUnknown;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;

/**
 * Оцінка найгіршого випадку з ai_models і provider_prices (арх. 8.9, крок 1). Ціни переводяться в пікодолари (10⁻¹²)
 * з округленням угору; для моделі береться найдорожчий з її ZDR-ендпоінтів (ZDR-маршрутизація може обрати будь-який),
 * а без ZDR-ендпоінтів — ціна моделі; для довгого запиту — ціна з pricing.overrides (min_prompt_tokens).
 */
final readonly class DatabaseCostEstimator implements CostEstimator
{
    private const int PICO_SCALE = 12;

    public function __construct(private ModelCatalog $catalog, private DatabaseManager $db) {}

    public function llm(array $models, int $promptTokens, int $maxTokens): int
    {
        if ($models === []) {
            throw new UsageCostUnknown('No models to estimate.');
        }

        $worst = 0;

        foreach ($models as $modelId) {
            $model = $this->model($modelId, AiModelKind::Llm);
            [$prompt, $completion] = $this->tokenPrices($model, $promptTokens);
            $request = $model->priceRequest === null ? 0 : self::pico($model->priceRequest);
            $pico = max(0, $promptTokens) * $prompt + max(0, $maxTokens) * $completion + $request;
            $worst = max($worst, self::picoToMicros($pico));
        }

        return $worst;
    }

    public function stt(string $model, int $durationMs): int
    {
        $info = $this->model($model, AiModelKind::Stt);
        $price = $info->priceAudioSecond ?? throw new UsageCostUnknown("No audio price for [{$model}].");

        // пікодолари за секунду × мілісекунди / 1000 → пікодолари; → мікродолари, угору.
        return self::picoToMicros(intdiv(self::pico($price) * max(0, $durationMs) + 999, 1000));
    }

    public function sms(string $provider, int $segments, CarbonImmutable $at): int
    {
        $db = $this->db->connection(TenantDb::CONNECTION);
        $price = $db->table('provider_prices')
            ->where('provider', $provider)
            ->where('unit', ProviderPriceUnit::SmsSegment->value)
            ->where('valid_from', '<=', CreditCalendar::moment($at))
            ->orderByDesc('valid_from')
            ->first(['price', 'currency']);

        if ($price === null) {
            throw new UsageCostUnknown("No SMS price of [{$provider}].");
        }

        $amount = Decimal::format(Decimal::scaled((string) $price->price, 6, roundUp: true) * max(0, $segments), 6);

        return FxRates::toMicros($db, $amount, (string) $price->currency, CreditCalendar::day($at));
    }

    private function model(string $modelId, AiModelKind $kind): AiModelInfo
    {
        $model = $this->catalog->model($modelId);

        if ($model === null || $model->kind !== $kind) {
            throw new UsageCostUnknown("Model [{$modelId}] is not in the catalog.");
        }

        return $model;
    }

    /**
     * Ціни входу й виходу за токен у пікодоларах: найдорожчий ZDR-ендпоінт або ціна моделі (з override для довгого
     * запиту, якщо він дорожчий).
     *
     * @return array{int, int}
     */
    private function tokenPrices(AiModelInfo $model, int $promptTokens): array
    {
        $prompts = [];
        $completions = [];

        foreach ($model->zdrEndpoints as $endpoint) {
            $prompts[] = $endpoint['price_prompt'];
            $completions[] = $endpoint['price_completion'];
        }

        $prompts[] = $model->pricePrompt;
        $completions[] = $model->priceCompletion;

        foreach ((array) ($model->pricing['overrides'] ?? []) as $override) {
            if (is_array($override) && is_int($override['min_prompt_tokens'] ?? null) && $promptTokens >= $override['min_prompt_tokens']) {
                $prompts[] = Decimal::fromJson($override['prompt'] ?? null);
                $completions[] = Decimal::fromJson($override['completion'] ?? null);
            }
        }

        $prompts = array_values(array_filter($prompts, fn (?string $price): bool => $price !== null));
        $completions = array_values(array_filter($completions, fn (?string $price): bool => $price !== null));

        if ($prompts === [] || $completions === []) {
            throw new UsageCostUnknown("No token prices for [{$model->modelId}].");
        }

        return [self::pico(Decimal::max($prompts)), self::pico(Decimal::max($completions))];
    }

    private static function pico(string $price): int
    {
        return Decimal::scaled($price, self::PICO_SCALE, roundUp: true);
    }

    private static function picoToMicros(int $pico): int
    {
        return intdiv($pico + 999_999, 1_000_000);
    }
}
