<?php

/*
 * Тексти сповіщень (арх. 9.3): майстру — у стрічці застосунку й push, власнику системи — журнал і пошта. Майстру —
 * лише відсотки, без сум.
 */

return [

    'credits' => [
        'low_title' => 'Кредити AI і SMS закінчуються',
        'low_body' => 'Залишилось :percent% кредитів на цей місяць.',
        'exhausted_title' => 'Кредити AI і SMS вичерпано',
        'exhausted_body' => 'Голосовий помічник і SMS зупинено до нового місяця чи поповнення. Розклад, записи й онлайн-запис працюють як завжди.',
        'daily_title' => 'Денний ліміт AI вичерпано',
        'daily_body' => 'Він оновиться о 00:00. Дії можна виконати вручну.',
    ],

    // Скринька розмов (задача 2.1.3, арх. 9.3): ім'я клієнтки й канал, без тексту листування й телефонів.
    'inbox' => [
        'attention_title' => ':name чекає на відповідь',
        'attention_body' => [
            'client_agent_off' => 'Нове повідомлення в :channel. Помічник поки не відповідає клієнтам — відповідайте самі.',
            'master_replying' => 'Нове повідомлення в :channel. Ви ведете цю розмову — помічник мовчить.',
            'ai_blocked' => 'Нове повідомлення в :channel. Помічника для цієї клієнтки вимкнено захистом.',
            'limits' => 'Нове повідомлення в :channel. Помічник зараз не відповідає — відповідайте самі.',
        ],
    ],

    // client:erase (задача 2.1.3): так виглядає сповіщення про розмову стертої клієнтки.
    'erased' => [
        'title' => 'Повідомлення клієнтки',
        'body' => 'Дані клієнтки стерто на її прохання.',
    ],

    'owner' => [
        'usage_subject' => 'Кредити тенанта :slug: використано :percent%',
        'usage_body' => "Тенант :slug (:tenant) використав :percent% кредитів за :period.\nЗвіт: credits:report --tenant=:slug",
        'daily_subject' => 'Денний ліміт AI тенанта :slug вичерпано',
        'daily_body' => "Тенант :slug (:tenant) вичерпав денний ліміт AI на :day.\nЗвіт: credits:report --tenant=:slug",
        // Шлюз OpenRouter (задача 1.5.2, арх. 8.2, 9.3).
        'model_params_subject' => 'AI: ланцюжки моделей непридатні для запитів',
        'model_params_body' => "ai:check-model-params на живому каталозі OpenRouter знайшов проблеми:\n:problems\n\nЗапити ролей з цими моделями з require_parameters: true не пройдуть. Перевірте config/ai.php і ai_settings.model_overrides.",
        'openrouter_credits_subject' => 'OpenRouter: баланс чи ліміт ключа :key вичерпано (402)',
        'openrouter_credits_body' => "OpenRouter відповів 402 на запит ключа :key.\nAI-виклики не проходять, доки баланс не поповнено чи ліміт ключа не піднято (openrouter:set-key-limits).",
        'agent_blocked_subject' => 'Агент майстра: хід зупинено canary-токеном',
        'agent_blocked_body' => "У ході :turn тенанта :tenant модель повторила canary-токен системного повідомлення (:where) — схоже, виконала вказівку з даних клієнтки (непрямий інджекшен, арх. 8.8.7).\nПлан відкинуто, майстер побачив «Команду зупинено». Перегляньте agent_steps цього ходу.",
        'reconcile_subject' => 'OpenRouter: витрата prod не збігається з обліком',
        'reconcile_body' => "З :from до :to OpenRouter списав \$:openrouter, а usage_events — \$:recorded (різниця \$:diff).\nМожливі причини: падіння між викликом і записом, виклики поза CostMeter, затримка /generation.",
    ],

];
