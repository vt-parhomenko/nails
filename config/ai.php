<?php

/*
 * AI-підсистема (арх. 8; задача 1.5.2 — шлюз OpenRouter). Файл має дві частини:
 *
 * 1. Ключі laravel/ai 1.5.0 (default, default_for_transcription, providers): SDK сховано за App\Modules\Ai\Contracts
 *    (AgentGateway, SttGateway), провайдери — лише наші: openrouter (ключ оточення: prod на продакшні, nonprod на
 *    staging і в CI), openrouter-bench (ключ bench лише для ai:stt-bench) і stub — детермінована локальна заглушка для
 *    dev без ключа (лише APP_ENV local/testing). Решту ключів SDK бере з власного конфігу (mergeConfigFrom).
 * 2. Наші налаштування: ролі й ланцюжки моделей (арх. 8.4), STT (8.3), ключі OpenRouter і їхні ліміти (8.2), повтори й
 *    таймаути (8.2), сирі запити (4.8, 9.6).
 *
 * Параметри запиту ролі не задаються вручну: RequestParams бере з каталогу (ai_models) лише ті, які підтримує хоча б один
 * доступний ZDR-ендпоінт кожної моделі ланцюжка (арх. 8.2). temperature, top_p та інші параметри семплінгу заборонені.
 * Моделі — ідентифікатори каталогу OpenRouter, перевірені 07.12.2026 (GET /api/v1/models, /endpoints/zdr,
 * /audio/transcriptions/models); ai:check-model-params стежить, щоб вони лишалися придатними.
 */

$driver = env('AI_DRIVER', 'openrouter') === 'stub' ? 'stub' : 'openrouter';
$baseUrl = rtrim((string) env('OPENROUTER_BASE_URL', 'https://openrouter.ai/api/v1'), '/');

return [

    'default' => $driver,
    'default_for_transcription' => $driver,

    'providers' => [
        'openrouter' => [
            'driver' => 'nails-openrouter',
            'key' => env('OPENROUTER_API_KEY'),
            'url' => $baseUrl,
            'x_title' => 'Nails',
        ],
        'openrouter-bench' => [
            'driver' => 'nails-openrouter',
            'key' => env('OPENROUTER_BENCH_API_KEY'),
            'url' => $baseUrl,
            'x_title' => 'Nails bench',
        ],
        'stub' => [
            'driver' => 'nails-stub',
        ],
    ],

    /*
     * openrouter — справжні виклики (потрібен OPENROUTER_API_KEY), stub — заглушка (dev без ключа, деякі тести).
     */
    'driver' => $driver,

    'openrouter' => [
        'base_url' => $baseUrl,
        // Акаунт у режимі «лише ZDR» (арх. 8.2): ендпоінти з Safety Retention недоступні, тож RequestParams і
        // ai:check-model-params їх не рахують. Змінювати лише разом із налаштуванням акаунта (Z5).
        'allow_safety_retention' => false,
        // Який ключ у OPENROUTER_API_KEY цього оточення: prod (продакшн) чи nonprod (staging, CI) — для алертів і звірки.
        'key_name' => (string) env('OPENROUTER_KEY_NAME', 'prod'),
        // Ключ Management API (ліміти й витрати ключів, арх. 8.2) — лише на продакшні в env/app.env (Z5).
        'management_key' => env('OPENROUTER_MANAGEMENT_KEY'),
        // Хеші ключів (поле hash з GET /api/v1/keys) і щоденні ліміти nonprod і bench у доларах [П].
        // Ліміт prod рахується: prod_limit_factor × сума денних лімітів AI активних тенантів (openrouter:set-key-limits).
        'keys' => [
            'prod' => ['hash' => env('OPENROUTER_KEY_HASH_PROD')],
            'nonprod' => ['hash' => env('OPENROUTER_KEY_HASH_NONPROD'), 'daily_limit_usd' => (string) env('OPENROUTER_NONPROD_DAILY_LIMIT_USD', '5')],
            'bench' => ['hash' => env('OPENROUTER_KEY_HASH_BENCH'), 'daily_limit_usd' => (string) env('OPENROUTER_BENCH_DAILY_LIMIT_USD', '2')],
        ],
        'prod_limit_factor' => '1.5',
        // Розбіжність витрати prod за добу між OpenRouter і usage_events, після якої — алерт власнику (ai:reconcile-costs).
        'reconcile_tolerance_usd' => '0.05',
        'reconcile_tolerance_percent' => 5,
    ],

    /*
     * Ролі (арх. 8.4). models — основна й запасні моделі в одному запиті (OpenRouter models[]): перехід на будь-яку помилку,
     * платимо за ту, що відповіла. Ескалація агента майстра — окремий ланцюжок зі своєю перевіркою.
     *
     * required — параметри, без яких роль не працює (інструменти, структурована відповідь); optional — бажані, їх
     * RequestParams надсилає лише тоді, коли весь ланцюжок їх підтримує (reasoning, seed). Обмеження виходу —
     * max_tokens або max_completion_tokens: береться перше, яке підтримує весь ланцюжок (OpenAI через Azure знає лише
     * max_completion_tokens). Ціни max_price — стеля ціни ендпоінта в доларах за 1M токенів (арх. 8.2).
     *
     * Ланцюжки з арх. 8.4 змінено в 1.5.2 за каталогом 07.12.2026 (арх. 8.4, 19): з «лише ZDR» у openai/gpt-6-luna і
     * gpt-6.1-terra лишається тільки ендпоінт Azure без max_tokens, а в google/gemini-3.5-flash-lite і gemini-4-hydrogen —
     * жодного ендпоінта. Тому запасна модель агента майстра — mistralai/mistral-large-4-0, охоронця —
     * google/gemma-4-31b-it (кандидати до evals).
     */
    'roles' => [
        'master_agent' => [
            'models' => ['anthropic/claude-haiku-5.5', 'mistralai/mistral-large-4-0'],
            'required' => ['tools', 'tool_choice'],
            'optional' => ['reasoning'],
            'max_tokens' => 1024,
            'max_steps' => 8,
            'step_timeout' => 25,
            'run_timeout' => 45,
            'reasoning_effort' => 'low',
            'max_price' => ['prompt' => '2', 'completion' => '10'],
        ],
        'master_agent_escalation' => [
            'models' => ['openai/gpt-6.1-terra'],
            'required' => ['tools', 'tool_choice'],
            'optional' => ['reasoning'],
            'max_tokens' => 1024,
            'max_steps' => 8,
            'step_timeout' => 25,
            'run_timeout' => 45,
            'reasoning_effort' => 'low',
            'max_price' => ['prompt' => '2', 'completion' => '10'],
        ],
        'client_agent' => [
            'models' => ['anthropic/claude-haiku-5.5', 'mistralai/mistral-large-4-0'],
            'required' => ['tools', 'tool_choice'],
            'optional' => ['reasoning'],
            'max_tokens' => 500,
            'max_steps' => 6,
            'step_timeout' => 25,
            'run_timeout' => 40,
            'reasoning_effort' => 'low',
            'max_price' => ['prompt' => '2', 'completion' => '10'],
        ],
        'guard_s1' => [
            'models' => ['openai/gpt-6-luna', 'google/gemma-4-31b-it'],
            'required' => ['response_format', 'structured_outputs'],
            'optional' => ['seed'],
            'max_tokens' => 300,
            'max_steps' => 1,
            'step_timeout' => 8,
            'run_timeout' => 8,
            'max_price' => ['prompt' => '2', 'completion' => '10'],
        ],
        'guard_s2' => [
            'models' => ['openai/gpt-6.1-terra', 'google/gemma-4-31b-it'],
            'required' => ['response_format', 'structured_outputs'],
            'optional' => ['seed'],
            'max_tokens' => 600,
            'max_steps' => 1,
            'step_timeout' => 20,
            'run_timeout' => 20,
            'max_price' => ['prompt' => '2', 'completion' => '10'],
        ],
    ],

    /*
     * Агент майстра (арх. 8.5; задача 1.5.5): сесія — команди одного користувача з паузами менше session_minutes [П]
     * (у її межах модель бачить history_exchanges останніх обмінів, а ref лишаються тими самими); у промпті — календар на
     * calendar_days і розклад на schedule_days днів (арх. 8.5.2); ref сесії живуть refs_ttl_hours.
     */
    'master' => [
        'session_minutes' => 10,
        'history_exchanges' => 3,
        'calendar_days' => 14,
        'schedule_days' => 7,
        'refs_ttl_hours' => 24,
        // План дій (арх. 8.5.4, 8.5.6; задача 1.5.6): строк картки до підтвердження і скільки годин після виконання план
        // можна відкотити [П].
        'plan_ttl_minutes' => 15,
        'undo_hours' => 24,
    ],

    // Відтворюваність охоронця (арх. 8.2): фіксований seed там, де його підтримує весь ланцюжок.
    'seed' => 7,

    // Сімейства (вендор до «/») охоронця й клієнтського агента не перетинаються за будь-якого fallback (арх. 8.4).
    'guard' => [
        'roles' => ['guard_s1', 'guard_s2'],
        'disjoint_families_with' => 'client_agent',
    ],

    /*
     * Розпізнавання мовлення (арх. 8.3): моделі по черзі — наступна на таймаут, 5xx, 429 або порожній текст (перемикає
     * наш код, не models[]). Параметри кожної моделі — лише ті, що є в її ZDR-ендпоінті (у Nova-3 немає
     * timestamp_granularities); temperature не надсилається. keyterms — ≤ 500 термінів по ≤ 50 символів, для Nova-3 —
     * топ-100: Deepgram приймає до 100 термінів і до 500 токенів на запит, більше — помилка (документація Deepgram
     * «Keyterm Prompting», 07.12.2026). max_items: 1000 у каталозі OpenRouter /audio/transcriptions/models — та сама
     * межа схеми для всіх STT-моделей, а не ліміт провайдера; чи вкладаються 100 українських термінів у 500 токенів —
     * перевірити бенчем 1.5.4 (арх. 8.3).
     */
    'stt' => [
        'models' => ['elevenlabs/scribe-v2', 'deepgram/nova-3'],
        'language' => 'uk',
        'timeout' => 15,
        'response_format' => 'verbose_json',
        'timestamp_granularities' => ['word'],
        'max_keyterms' => 500,
        'max_keyterm_length' => 50,
        'model_keyterms' => ['deepgram/nova-3' => 100],
        // Кандидати бенчу (1.5.4): мають бути в каталозі й знімку, ai:check-model-params перевіряє і їх.
        'bench_models' => ['mistralai/voxtral-small-transcribe-3-0', 'microsoft/mai-transcribe-2.5'],
        // Слова з упевненістю моделі нижче порогу — low_confidence_spans у voice_inputs (підсвітити в застосунку, 1.6) [П].
        'low_confidence_threshold' => 0.6,
    ],

    /*
     * Словник підказок STT (keyterms, арх. 8.3; задача 1.5.3): VocabularyBuilder на тенант і видимість учасника (власниця —
     * усі клієнти, майстер студії — свої, арх. 5.6), кеш у redis-cache, скидання за ClientsChanged, ServicesChanged і
     * AppointmentChanged. Порядок (перші 100 отримує Nova-3 і вбудоване розпізнавання Android): розмовні назви клієнтів,
     * які майстер уже обирав → імена клієнтів за близькістю записів → послуги, їхні назви й синоніми довідника →
     * доменний список → розмовні форми імен (name_variants) → решта слів імен (прізвища). Межі — ai.stt.max_keyterms і
     * max_keyterm_length.
     */
    'vocabulary' => [
        // Клієнти з записом за останні client_months місяців або в майбутньому (чи створені за цей час), до max_clients.
        'client_months' => 12,
        'max_clients' => 300,
        'cache_ttl' => 21600,
        // Статичний доменний список ≈ 60 термінів (послуги, розклад, суржикові форми).
        'domain_terms' => resource_path('ai/stt-domain-terms.json'),
    ],

    /*
     * Аудіо голосових команд (voice_inputs, арх. 8.3, 9.6): приватний диск voice, строк — ai_settings.audio_retention_days
     * тенанта (типово audio_retention_days); з keep_for_dataset — доки згоду не відкликано. Формати — те, що пише застосунок
     * (M4A, AAC у MPEG-4), і те, що приймає OpenRouter STT.
     */
    'voice' => [
        'disk' => 'voice',
        'audio_retention_days' => 30,
        'mime_types' => ['audio/mp4', 'audio/m4a', 'audio/x-m4a', 'audio/aac', 'audio/mpeg', 'audio/ogg', 'audio/webm', 'audio/wav', 'audio/x-wav', 'audio/flac'],
    ],

    /*
     * Бенч STT (ai:stt-bench, арх. 8.10; інструмент — задача 1.5.3, прогін і вибір моделі — 1.5.4): ключ bench
     * (OPENROUTER_BENCH_API_KEY, провайдер openrouter-bench), набір фраз замовника — у приватному сховищі, не в git
     * (docs/stt-bench.md). Витрати ключа bench щодня переносить у system_costs openrouter:sync-key-usage; max_usd —
     * жорстка стеля одного прогону поверх ліміту ключа [П].
     */
    'bench' => [
        'dataset' => storage_path('app/private/stt-bench'),
        'max_usd' => (string) env('AI_STT_BENCH_MAX_USD', '2'),
        'keyterms' => [0, 100, 500],
        'languages' => ['uk', 'auto'],
    ],

    /*
     * Повтори й таймаути (арх. 8.2): один повтор на помилку з'єднання, 5xx або 429 з паузою 0,5–1,5 с, якщо до межі
     * ходу лишилося не менше min_remaining_seconds; 400, 401, 403 не повторюються; 402 — алерт власнику.
     */
    'retry' => [
        'pause_ms' => [500, 1500],
        'min_remaining_seconds' => 5,
    ],
    'http' => [
        'connect_timeout' => 5,
    ],

    // Найгірша оцінка вхідних токенів кроку для бюджету (арх. 8.9): байти UTF-8 запиту / bytes_per_token.
    'estimate' => [
        'bytes_per_token' => 3,
    ],

    // Сирі запити й відповіді кроків LLM (ai_payloads, арх. 4.8, 9.6).
    'payloads' => [
        'enabled' => (bool) env('AI_PAYLOADS_ENABLED', true),
        'ttl_days' => 30,
    ],

    // HMAC тенанта в полі user (арх. 8.2): ключ окремий від APP_KEY не обов'язковий, але й не ПД.
    'user_hash_key' => (string) env('AI_USER_HASH_KEY', ''),

    // Canary-токен у системному повідомленні агента майстра (арх. 8.8.7, задача 1.5.8): HMAC тенанта цим ключем, без
    // нього — APP_KEY. Зміна ключа змінює токен і системне повідомлення (кеш промпту OpenRouter почнеться наново).
    'canary_key' => (string) env('AI_CANARY_KEY', ''),

    // Заглушка (AI_DRIVER=stub): сценарії відповідей і стенограм для dev без ключа.
    'stub' => [
        'scenarios' => resource_path('ai/stub-scenarios.json'),
        // Стенограма будь-якого аудіо замість сценарію (перевірити в dev іншу фразу без перезбирання). Ще гнучкіше —
        // ai:stub-transcript (стенограма в кеші, перекриває і цю змінну, і сценарій).
        'transcript' => env('AI_STUB_TRANSCRIPT'),
        // Пояс, у якому заглушка рахує дати сценаріїв ({date:today+2}, {date:next_monday}): пояс тенантів (арх. 4.0).
        'timezone' => 'Europe/Kyiv',
    ],

    /*
     * Evals агента майстра (арх. 8.10; задача 1.5.7): /internal/ai-eval/* лише в APP_ENV=eval (токен AI_EVAL_TOKEN),
     * датасети й раннер promptfoo — evals/ у корені репозиторію, фікстури кабінетів — evals/fixtures. Бюджет прогону з
     * жорсткою зупинкою (арх. 8.2): ci — підмножина в CI, nightly — нічний повний набір × 3 з матрицею моделей [П]
     * (погоджує замовник разом з денним лімітом ключа nonprod, Z5). key_label — назва ключа nonprod в OpenRouter: інший
     * ключ (prod) середовище eval не прийме. models — моделі, які можна підставити матрицею (перевіряє ai:check-model-params).
     */
    'evals' => [
        'token' => env('AI_EVAL_TOKEN'),
        'key_label' => (string) env('AI_EVAL_KEY_LABEL', 'nonprod'),
        'budgets' => [
            'ci' => (string) env('AI_EVALS_CI_BUDGET_USD', '1'),
            'nightly' => (string) env('AI_EVALS_NIGHTLY_BUDGET_USD', '5'),
        ],
        'models' => ['anthropic/claude-haiku-5.5', 'mistralai/mistral-large-4-0', 'openai/gpt-6-luna', 'openai/gpt-6.1-terra'],
        'fixtures' => base_path('evals/fixtures'),
    ],

    // Знімок каталогу OpenRouter для ai:check-model-params у CI і для dev без інтернету (ai:catalog-snapshot).
    'catalog_snapshot' => resource_path('ai/catalog-snapshot.json'),

];
