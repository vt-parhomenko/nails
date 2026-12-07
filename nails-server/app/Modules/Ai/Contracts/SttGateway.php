<?php

namespace App\Modules\Ai\Contracts;

use App\Modules\Ai\Data\SttRequest;
use App\Modules\Ai\Data\Transcript;
use App\Modules\Ai\Exceptions\AiUnavailable;
use App\Modules\Ai\Exceptions\SttFailed;
use App\Modules\Billing\Exceptions\DailyAiLimitExceeded;
use App\Modules\Billing\Exceptions\InsufficientCredits;
use App\Modules\Billing\Exceptions\UsageCostUnknown;

/**
 * Розпізнавання мовлення через OpenRouter /audio/transcriptions (арх. 8.3): моделі config ai.stt.models по черзі —
 * наступна на таймаут, 5xx, 429 або порожній текст; language: uk, keyterms у межах моделі, verbose_json зі словами там,
 * де ендпоінт це підтримує. Кожна спроба — платний виклик через CostMeter. Поза транзакцією БД.
 */
interface SttGateway
{
    /**
     * @throws InsufficientCredits
     * @throws DailyAiLimitExceeded
     * @throws UsageCostUnknown
     * @throws SttFailed жодна модель не дала тексту (turn.failed stt_failed, арх. 8.3)
     * @throws AiUnavailable OpenRouter не налаштовано (немає ключа, заглушка поза local/testing)
     */
    public function transcribe(SttRequest $request): Transcript;
}
