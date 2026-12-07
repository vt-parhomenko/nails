<?php

namespace App\Modules\Billing\Contracts;

use App\Modules\Billing\Exceptions\UsageCostUnknown;
use Carbon\CarbonImmutable;

/**
 * Оцінка найгіршого випадку собівартості перед викликом (арх. 8.9, крок 1), у мікродоларах з округленням угору. Ціни —
 * з ai_models (найдорожчий ZDR-ендпоінт моделі: запит маршрутизується лише на ZDR) і provider_prices; гривні — за
 * курсом НБУ на дату (fx_rates).
 */
interface CostEstimator
{
    /**
     * Крок LLM: вхідні токени × ціна входу + $maxTokens × ціна виходу найдорожчої моделі ланцюжка (основна й запасні з
     * models[]: платимо за ту, що фактично відповіла).
     *
     * @param  list<string>  $models
     *
     * @throws UsageCostUnknown
     */
    public function llm(array $models, int $promptTokens, int $maxTokens): int;

    /**
     * Розпізнавання мовлення: тривалість × ціна секунди моделі.
     *
     * @throws UsageCostUnknown
     */
    public function stt(string $model, int $durationMs): int;

    /**
     * SMS: сегменти × чинний тариф провайдера на момент $at.
     *
     * @throws UsageCostUnknown
     */
    public function sms(string $provider, int $segments, CarbonImmutable $at): int;
}
