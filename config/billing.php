<?php

/*
 * Облік витрат у кредитах (арх. 8.9, 4.9; задача 1.5.1). 1 кредит = 1 мікродолар собівартості × markup. Майстер бачить
 * лише відсоток залишку (GET /api/v1/usage); суми бачить оператор (credits:report). Значення лімітів — припущення [П]
 * (арх. 17), стартові ліміти тенанта погоджує замовник (Z16). Усі суми в доларах — десяткові рядки: у коді вони
 * переводяться в цілі мікродолари без float (App\Modules\Billing\Support\Decimal).
 */

return [

    /*
     * Період — календарний місяць, доба денного ліміту — календарний день, обидва за Києвом (арх. 8.9), незалежно від
     * часового поясу тенанта.
     */
    'timezone' => 'Europe/Kyiv',

    /*
     * Ліміт нового тенанта (tenant:create, demo:seed): місячний обсяг, денний ліміт AI, частка клієнтського агента в
     * денному ліміті, націнка, SMS і бюджети одного ходу (собівартість, а не кредити). Змінює оператор:
     * credits:set-allowance. Місячний обсяг за замовчуванням — базова підписка $10 з ТЗ [П], денний ліміт — $3 (Z16).
     */
    'defaults' => [
        'monthly_usd' => (string) env('CREDITS_DEFAULT_MONTHLY_USD', '10'),
        'daily_ai_usd' => (string) env('CREDITS_DEFAULT_DAILY_AI_USD', '3'),
        'client_agent_share' => '0.6',
        'markup' => '1.0',
        'sms_enabled' => true,
        'run_budgets_usd' => [
            'master_turn' => '0.05',
            'client_turn' => '0.02',
            'guard_s1' => '0.005',
            'guard_s2' => '0.03',
        ],
    ],

    /*
     * Пороги сповіщень (арх. 8.9): майстру (у студії — власниці) — за залишком кредитів у відсотках, власнику системи — за
     * використанням. Кожен поріг — щонайбільше одне сповіщення за період; поповнення знову «озброює» пройдені пороги.
     */
    'alerts' => [
        'staff_remaining_percent' => [20, 5, 0],
        'owner_used_percent' => [80, 95, 100],
    ],

    /*
     * Офіційний курс НБУ (fx:sync-nbu, арх. 8.9): гривневі ціни (SMS TurboSMS) переводяться в долари за курсом на дату.
     * Відкритий API без ключа: ?valcode=USD&date=YYYYMMDD&json.
     */
    'nbu' => [
        'url' => (string) env('NBU_RATES_URL', 'https://bank.gov.ua/NBUStatService/v1/statdirectory/exchange'),
    ],

    /*
     * Каталог моделей OpenRouter (openrouter:sync-models → ai_models, арх. 8.2): /models, /audio/transcriptions/models і
     * /endpoints/zdr відкриті, ключ не потрібен. Ключі prod/nonprod/bench (Z5) — у 1.5.2.
     */
    'openrouter' => [
        'base_url' => rtrim((string) env('OPENROUTER_BASE_URL', 'https://openrouter.ai/api/v1'), '/'),
        // Захист від зіпсованої відповіді: менше моделей у каталозі — синхронізацію скасовано, ai_models не змінено.
        'min_models' => 20,
    ],

];
