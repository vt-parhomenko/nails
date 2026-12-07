<?php

/*
 * Тексти AI-підсистеми для консолі й алертів власнику системи (арх. 8.2, задача 1.5.2). Без ПД.
 */

return [

    'params' => [
        'empty_chain' => 'ланцюжок моделей порожній',
        'unknown_model' => ':model: немає в каталозі OpenRouter (ai_models) — openrouter:sync-models',
        'wrong_kind' => ':model: не модель виду :kind',
        'no_zdr' => ':model: немає жодного ZDR-ендпоінта',
        'safety_retention_only' => ':model: усі ZDR-ендпоінти з Safety Retention, а акаунт у режимі «лише ZDR»',
        'missing' => ':model: жоден доступний ZDR-ендпоінт не підтримує разом: :parameters',
        'no_common_token_limit' => 'для :models немає спільного обмеження виходу (max_tokens чи max_completion_tokens)',
        'families' => 'сімейства охоронця й клієнтського агента перетинаються (:families), ланцюжки: :guard / :client',
        'override' => 'перевизначення тенанта :tenant',
        'bad_override' => 'некоректне перевизначення ролі :role',
    ],

    'check' => [
        'ok' => 'Параметри моделей у порядку: ролей :roles, моделей STT :stt.',
        'role' => ':role: :models → :parameters',
        'stt' => 'STT :model → :parameters',
        'failed' => 'Знайдено проблем: :count.',
        'snapshot_missing' => 'Знімка каталогу немає: :path',
    ],

    'snapshot' => [
        'written' => 'Знімок каталогу записано: :path (моделей :count).',
        'loaded' => 'Каталог із знімка завантажено в ai_models: моделей :count.',
        'skipped' => 'ai_models уже заповнено (:count) — знімок не завантажено.',
        'missing_model' => 'Моделі :model немає в ai_models — спершу openrouter:sync-models.',
    ],

    'keys' => [
        'no_management_key' => 'OPENROUTER_MANAGEMENT_KEY не задано: ліміти й витрати ключів недоступні (Z5).',
        'no_hash' => 'Ключ :key: хеш не задано (OPENROUTER_KEY_HASH_*), пропущено.',
        'limit' => 'Ключ :key: ліміт $:limit на добу (скидання опівночі UTC).',
        'usage' => 'Ключ :key: витрачено з минулого знімка $:usd.',
        'baseline' => 'Ключ :key: перший знімок ($:usd накопичено) — витрату порахуємо з наступного.',
        'failed' => 'Ключ :key: OpenRouter відповів помилкою: :error',
    ],

    'reconcile' => [
        'finalize' => 'Оцінки без факту: тенантів :tenants, задачі поставлено в ai-maint.',
        'compared' => 'Витрата prod з минулого знімка: OpenRouter $:openrouter, usage_events $:recorded.',
        'baseline' => 'Перший знімок ключа prod — звірку зробимо з наступного запуску.',
        'skipped' => 'Ключ prod недоступний для звірки: :reason',
    ],

    'payloads' => [
        'pruned' => 'Видалено прострочених сирих запитів LLM: :count.',
    ],

    'voice' => [
        'pruned' => 'Видалено аудіо голосових команд зі строком, що минув: :count.',
    ],

    'stub' => [
        'local_only' => 'Заглушка AI працює лише в APP_ENV local і testing.',
        'unknown_phrase' => 'Немає фрази «:phrase» у сценаріях заглушки. Є: :phrases.',
        'current' => 'Заглушка STT зараз «розпізнає» будь-яке аудіо як: «:text»',
    ],

    'bench' => [
        'init' => 'Заготовок для нових аудіо додано: :count (:file). Впишіть text і entities кожної фрази.',
        'no_configs' => 'Немає жодного варіанта бенчу: перевірте --models (моделі мають бути в каталозі OpenRouter, ai_models).',
        'plan' => 'Фраз :phrases × варіантів :configs × повторів :repeat = викликів :calls. Словник: :vocabulary термінів (:source). Оцінка згори: $:estimate, стеля прогону: $:max.',
        'price' => '  :model: хвилина аудіо за ціною каталогу — $:usd (оцінка до виклику; факт — usage.cost у звіті).',
        'over_budget' => 'Оцінка більша за стелю: прогін зупиниться, щойно наступний виклик вийде за неї (--max-usd).',
        'domain_only' => 'Немає vocabulary.txt і не задано --tenant: варіанти зі словником отримають лише доменний список, без імен клієнтів.',
        'unknown_tenant' => 'Немає тенанта зі slug :slug.',
        'no_key' => 'OPENROUTER_BENCH_API_KEY не задано: бенч ходить лише ключем bench (Z5). Для перевірки набору — --dry-run або --stub.',
        'stub' => 'Заглушка замість OpenRouter: перевіряються набір і інструмент, метрики нічого не означають.',
        'stopped' => 'Прогін зупинено: :reason (budget — стеля --max-usd, http_401 — ключ bench недійсний, http_402 — вичерпано баланс чи ліміт ключа).',
        'done' => 'Готово, витрачено $:spent. Звіт: :json і :md (містять розпізнані тексти — ПД, не виносьте зі сховища).',
    ],

];
