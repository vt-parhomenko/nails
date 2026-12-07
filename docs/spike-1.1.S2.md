# Спайк 1.1.S2 — OpenRouter STT і `laravel/ai` (частина без ключа)

**Дата:** 2026-12-07. **Задача плану:** 1.1.S2 (`docs/implementation-plan.md`), виконано разом із 1.5.2 у тій частині, яку можна
перевірити без ключа OpenRouter (Z5). **Розділи архітектури:** 8.2, 8.3, 8.4, 19.

## Висновок

**Спайк не закрито: усе, що потребує запиту з ключем, не перевірено.** Без ключа зроблено: розбір коду `laravel/ai` 1.5.0,
звірка з документацією OpenRouter (openrouter.ai/docs, `llms.txt`, API reference, 07.12.2026) і аналіз відкритого каталогу
(`GET /api/v1/models`, `/api/v1/endpoints/zdr`, `/api/v1/audio/transcriptions/models` — 464 LLM, 32 STT, 1051 ZDR-ендпоінт).

Головна знахідка, що змінила конфігурацію: **ланцюжки арх. 8.4 не проходять з налаштуванням акаунта «лише ZDR»**, якого
вимагає сама архітектура (8.2). OpenRouter позначає ZDR-ендпоінти з Safety Retention (`safety_retention: true` у
`/endpoints/zdr`; «A ZDR-enforced request reaches these endpoints only when the account allows Safety Retention»). Таких
157 з 1051, серед них:

| Модель (арх. 8.4) | ZDR-ендпоінти | З «лише ZDR» лишається |
|---|---|---|
| `anthropic/claude-haiku-5.5` | Vertex, Bedrock — без Safety Retention | обидва (`max_tokens`, без `max_completion_tokens`) |
| `openai/gpt-6-luna` | OpenAI ×3 (Safety Retention), Azure | лише Azure — **є `max_completion_tokens`, немає `max_tokens`** |
| `openai/gpt-6.1-terra` | OpenAI ×3 (Safety Retention), Azure | лише Azure — так само без `max_tokens` |
| `google/gemini-3.5-flash-lite` | Vertex ×3 — усі з Safety Retention | **жодного** |
| `google/gemini-4-hydrogen` | Vertex ×2 — усі з Safety Retention | **жодного** |
| `mistralai/mistral-large-4-0` | `mistral/zdr` | так (`max_tokens`, `tools`, `reasoning`, `seed`) |
| `google/gemma-4-31b-it` | кілька сторонніх | так (`structured_outputs`, `max_completion_tokens`, `seed`) |

Тобто: агент майстра Haiku + Luna не має спільного обмеження виходу (`max_tokens` у Luna/Azure немає, `max_completion_tokens`
у Haiku немає), а запасні моделі охоронця Gemini недоступні зовсім. `ai:check-model-params` на живому каталозі з ланцюжками
8.4 дає (07.12.2026):

```
master_agent: для anthropic/claude-haiku-5.5, openai/gpt-6-luna немає спільного обмеження виходу (max_tokens чи max_completion_tokens)
guard_s1: google/gemini-3.5-flash-lite: усі ZDR-ендпоінти з Safety Retention, а акаунт у режимі «лише ZDR»
guard_s2: google/gemini-4-hydrogen: усі ZDR-ендпоінти з Safety Retention, а акаунт у режимі «лише ZDR»
```

З дозволеним Safety Retention ці ланцюжки проходять. Послаблювати приватність не стали: **прийнято ланцюжки, що проходять з
«лише ZDR»** (`config/ai.php`, арх. 8.4): запасна модель агентів — `mistralai/mistral-large-4-0`, ескалація — `openai/gpt-6.1-terra`
з `max_completion_tokens`, охоронець — `openai/gpt-6-luna` / `openai/gpt-6.1-terra` + `google/gemma-4-31b-it`. Якість
Mistral Large 4 і Gemma 4 31B українською не міряна — це кандидати до evals (1.5.7, 2.6). Якщо OpenRouter при
`require_parameters: true` вважає `max_tokens` і `max_completion_tokens` одним параметром (документація: «shares max_tokens
semantics», але `supported_parameters` їх розрізняє), Luna можна повернути запасною агента майстра — це перше, що перевірити з ключем.

## Що з'ясовано без ключа

### `laravel/ai` 1.5.0 (код тегу v1.5.0, `aaf12499`)

- OpenRouter-драйвер шле Chat Completions з `model`, `messages`, `tools`, `tool_choice: auto` (завжди, коли є інструменти),
  `max_tokens` (з `maxTokens()`/`#[MaxTokens]`), `response_format` json_schema (зі `#[Strict]` — `strict: true`),
  `temperature`/`top_p` лише якщо задано; поля з `HasProviderOptions::providerOptions()` зливаються в тіло — так ідуть
  `models[]`, `provider`, `user`, `session_id`, `reasoning`, `seed`, `max_completion_tokens`.
- `#[CacheInstructions]` додає `cache_control: {type: ephemeral}` до системного повідомлення. Атрибути SDK читає з класу без
  успадкування (`ReflectionClass::getAttributes`), тож у підкласі агента їх треба повторювати.
- Middleware агента (`HasMiddleware`) обгортає **кожен крок** LLM (`PendingStep` → `StepResult`): виклики інструментів ідуть
  після middleware, тож облік кроку через `CostMeter` охоплює рівно платний HTTP-запит. `StepResult::stop()` зупиняє хід
  без винятку — так зроблено `BudgetMiddleware`.
- `usage.cost` і `id` (id генерації) — у сирій відповіді кроку (`StepResponse->raw`, `Illuminate\Http\Client\Response`); SDK
  їх не мапить. У STT `TranscriptionResponse` не має `words` і `usage.cost` — беремо з `raw`, а id — із заголовка `X-Generation-Id`.
- Власні повтори SDK: 429/502/503/504/520/522/524 з `Retry-After` ≤ 10 с, до 2 спроб — вимкнено в `NailsOpenRouterGateway`,
  щоб не з'їдати бюджет часу ходу; повтор робить наш `RetryPolicy` (арх. 8.2). Помилки SDK: 401 → `InvalidApiKeyException`,
  402 → `InsufficientCreditsException`, 429 → `RateLimitedException`, 5xx → `ProviderOverloadedException`, з'єднання й таймаут →
  `ProviderConnectionException`, решта — `RequestException`.
- Failover SDK — лише між провайдерами SDK (`Lab`), не між моделями: запасна модель — `models[]` OpenRouter.
- Міграції SDK (`agent_conversations`) лише публікуються, не завантажуються; конфіг SDK (`config/ai.php`) зливається з нашим за
  ключами верхнього рівня — наш `providers` замінює весь список провайдерів SDK.

### OpenRouter: документація (07.12.2026)

- `usage.cost` — «Total cost of the request in USD» (STT) / «Cost of the completion» (chat), JSON-число; валюта — долари
  (раніше сторінка писала «credits», арх. 19). Генерація: `GET /api/v1/generation?id=` → `total_cost`.
- `models[]`: «If the first model returns an error, OpenRouter will automatically try the next», платимо за модель із поля `model`
  відповіді. `max_price` — стеля в $ за 1M токенів (рядки).
- `require_parameters: true` — «the request won't even be routed to that provider». Що повертає OpenRouter, коли ендпоінтів не
  лишилося, документація прямо не описує (каталог помилок: 400 `invalid_request`, 404 `not_found`); перевірка — `ai:smoke --probe`.
- STT (`POST /api/v1/audio/transcriptions`): `input_audio {data, format: m4a}`, `language`, `keyterms` (схема API: ≤ 1000 по
  ≤ 100 символів; «rejected with a 400 when the selected model cannot use keyterms»), `response_format: verbose_json` +
  `timestamp_granularities` («Providers that do not return structured output reject verbose_json with a 400»), `temperature`,
  `prompt` (Scribe і Deepgram його ігнорують), `provider {order, only, ignore, allow_fallbacks, zdr, data_collection, options}` —
  **`require_parameters` і `models[]` у STT немає**, `user` і `session_id` провайдеру не передаються. Відповідь: `text`,
  `words[] {word, start, end, confidence?, type?}` (`type: audio_event` — не слово), `usage {seconds, cost}`, заголовок `X-Generation-Id`.
- Параметри STT-моделей — у `/audio/transcriptions/models` (`output_modalities[].supported_parameters` моделі й кожного
  `endpoints[]`), а не в `/endpoints/zdr` (там у STT порожньо). Scribe v2: `response_format`, `timestamp_granularities`,
  `diarize`, `keyterms` (max_items 1000); **Nova-3: без `timestamp_granularities`**; Voxtral Small Transcribe 3: без `diarize`;
  MAI-Transcribe 2.5: усе. `temperature` не має жодна STT-модель — тож не надсилається (арх. 8.3 допускала `temperature: 0`).
  Каталог тепер зберігає параметри STT-ендпоінта за тегом (`OpenRouterCatalog`).
- Ключі: `GET /api/v1/key` (поточний), Management API `GET/PATCH /api/v1/keys/{hash}`: `usage` (накопичено, $), `usage_daily`
  (поточна доба UTC), `limit`, `limit_reset: daily|weekly|monthly` (скидання опівночі UTC). Щоденну витрату nonprod і bench
  рахуємо різницею накопиченого між знімками (`ai_key_usage_snapshots`).
- Ідентифікатори всіх моделей config/ai.php і кандидатів бенчу є в каталозі 07.12.2026 (знімок — `resources/ai/catalog-snapshot.json`).

## Не перевірено (потрібен ключ, Z5) і як перевірити

Усе нижче — з ключем `bench` (або `nonprod`) у `.env` dev-стека: `AI_DRIVER=openrouter`, `OPENROUTER_API_KEY=…`,
`OPENROUTER_KEY_NAME=nonprod`, `dc restart app horizon`; кредити демо-тенанта — `dc run --rm ops credits:grant demo --usd=1 --reason="спайк 1.1.S2"`.

| Що | Команда | Що записати |
|---|---|---|
| Реальний хід кожної ролі з `require_parameters: true` на основній моделі | `dc exec app php artisan ai:smoke demo --role=<роль>` для 5 ролей | модель і провайдер кроку, `usage.cost` (валюта, наявність), `usage_events.cost_status = final` |
| Те саме на кожній запасній моделі | тимчасово `ai.roles.<роль>.models` = лише запасна (`.env`/tinker) і `ai:smoke` | що запит проходить; якщо ні — текст помилки |
| Поведінка «немає ендпоінтів» | `dc exec app php artisan ai:smoke demo --role=master_agent --probe` (навмисно `temperature: 0` з `require_parameters`) | код і тіло помилки; чи пробує OpenRouter наступну модель `models[]` |
| `max_tokens` ↔ `max_completion_tokens` | `ai:smoke demo --role=master_agent` з ланцюжком `[haiku, gpt-6-luna]` і першою моделлю Luna | чи пропускає Azure-ендпоінт Luna запит з `max_tokens` |
| STT m4a → Scribe v2 і Nova-3: `language`, `keyterms`, `verbose_json`, `words`, `usage.cost`, `X-Generation-Id` | `ai:smoke demo --audio=/app/storage/app/sample.m4a --duration=<мс>`; Nova — з `ai.stt.models = [nova-3]` | текст, слова, вартість, id; ліміт keyterms Deepgram (100 → 1000?) |
| Одиниця ціни MAI-Transcribe 2.5 у каталозі (`pricing.prompt` 0.1 — схоже на $/год, а не $/с; 1.5.3, арх. 19) і решта STT-кандидатів на фразах майстра | `ai:stt-bench --dry-run`, потім `ai:stt-bench` з ключем bench (`docs/stt-bench.md`) | `usage.cost` проти `usage.seconds` MAI у JSON-звіті; якщо $/год — виправити одиницю в `openrouter:sync-models` |
| Налаштування акаунта «лише ZDR», Guardrail, вимкнене логування й Broadcast | вебінтерфейс OpenRouter (Z5) | знімок налаштувань у висновку |
| `/generation` для оцінки без `usage.cost`, `/key`, Management API | `ai:reconcile-costs`, `openrouter:set-key-limits --dry-run`, потім без `--dry-run` (Management-ключ) | відповіді; ліміти в кабінеті OpenRouter |

Після перевірки — оновити цей документ, арх. 8.2–8.4 і 19, позначити 1.1.S2 виконаним у плані.
