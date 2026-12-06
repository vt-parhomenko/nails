<?php

namespace App\Modules\Ai\Contracts;

use App\Modules\Ai\Data\AgentRequest;
use App\Modules\Ai\Data\AgentResult;
use App\Modules\Ai\Exceptions\AiUnavailable;
use App\Modules\Ai\Exceptions\ModelChainUnavailable;
use App\Modules\Billing\Exceptions\DailyAiLimitExceeded;
use App\Modules\Billing\Exceptions\InsufficientCredits;
use App\Modules\Billing\Exceptions\UsageCostUnknown;

/**
 * Хід агента з інструментами чи перевірка охоронця через OpenRouter (арх. 8.0 п. 4, 8.2). SDK laravel/ai 1.5.0 сховано
 * за цим контрактом: інструменти — App\Modules\Ai\Contracts\AgentTool, результат — власні DTO.
 *
 * Кожен крок LLM — платний виклик через Billing\Contracts\CostMeter (перевірка лімітів → виклик → факт, арх. 8.9);
 * перед кроком BudgetMiddleware зупиняє хід, якщо найгірша вартість наступного кроку виходить за бюджет ходу.
 * Повтори — один на помилку з'єднання, 5xx чи 429 (арх. 8.2); запасна модель — models[] того самого запиту.
 * Викликається поза транзакцією БД (задача ходу — #[ManualTenantTransactions]).
 */
interface AgentGateway
{
    /**
     * @throws InsufficientCredits кредитів тенанта не вистачає на крок (402 credits_exhausted)
     * @throws DailyAiLimitExceeded денний ліміт AI (429 ai_daily_limit)
     * @throws UsageCostUnknown моделі немає в каталозі ai_models (не синхронізовано)
     * @throws ModelChainUnavailable жодна модель ланцюжка не має ZDR-ендпоінта з потрібними параметрами
     * @throws AiUnavailable OpenRouter не відповів (після повтору), ключа немає чи запит відхилено
     */
    public function run(AgentRequest $request): AgentResult;
}
