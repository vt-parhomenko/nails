# План реалізації

**Стан на 2026-12-06.** План побудовано на основі архітектури (`/Users/vitaliyparhomenko/nails/docs/architecture.md`) і порядку етапів із ТЗ (`/Users/vitaliyparhomenko/nails/specification.md`). Посилання виду «арх. 8.5» ведуть на розділи архітектури. Оцінок у людино-годинах навмисно немає: для них поки немає підстав.

---

## 0. Як читати план

- **Нумерація** `етап.віха.задача`, наприклад `1.2.4`. Спайки — дослідні задачі з обов'язковим письмовим висновком — мають суфікс `S`: `1.1.S1`.
- **Потоки виконання:**

  | Потік | Що охоплює |
  |---|---|
  | **BE** | сервер Laravel |
  | **WEB** | публічні сторінки та веб-адмінка |
  | **AND** | Android |
  | **AI** | AI-підсистема на сервері |
  | **OPS** | інфраструктура, CI, деплой |
  | **QA** | наскрізні перевірки |
  | **Z** | дії замовника |

- **«Залежить від»** — задачі, які мають бути готові до початку. **«‖»** — з чим задачу можна робити паралельно.
- **«Готово, коли»** — критерії приймання задачі. Вони доповнюють загальні критерії з розділу 1.
- **Точка рішення** — місце, де потрібне рішення замовника або висновок спайку, перш ніж іти далі.

---

## 1. Загальні критерії готовності (для кожної задачі)

1. Код потрапив у `main` через PR з рев'ю. CI зелений: для сервера — `quality`, `tests`, `arch`, `openapi`; для Android — lint і unit-тести.
2. Кожна нова тенантна таблиця й `SECURITY DEFINER`-функція проходить тест каталогу RLS (арх. 5.7, п. 1). Нові FK складені з `tenant_id`. З 1.2.8 нова тенантна таблиця має рядки в `Tests\Support\Isolation\TenantFixture`, а новий маршрут — запит у `IsolationProbes` (інакше падають `TenantTablesIsolationTest` і `ApiIsolationTest`, арх. 5.7).
3. Нові ендпоінти є в `openapi/openapi.json`. Помилки віддаються як `problem+json` з полем `code` (арх. 7.11).
4. Рядки інтерфейсу, повідомлень і SMS лежать у локалізації `uk`, жорстко зашитих рядків немає.
5. Версії залежностей точні, lock-файли оновлено, Docker-образи закріплено за digest, а дії CI — за SHA.
6. Міграції лише розширюють схему (expand). Видалення колонок робимо окремим релізом.
7. У логах немає ПД і секретів: процесор маскування покрито тестом.
8. Задачі черг реалізують `TenantJob` або мають позначку `#[SystemJob]`. Бізнес-логіка живе в Actions.
9. Зміни в AI-коді, промптах і схемах інструментів проходять CI-підмножину evals (арх. 8.10).
10. Якщо рішення відрізняється від архітектури, архітектуру оновлено в тому самому PR.
11. Інтерфейс за принципом арх. 1.5: просто і зрозуміло, стандартні компоненти (Material 3, shadcn/ui, прототип для публічних сторінок) без кастомного оформлення. Кольори, шрифти й відступи — лише з теми (`:core:designsystem`, CSS-змінні), без зашитих значень в екранах. Візуальний дизайн — окрема робота пізніше.

---

## 2. Карта етапів і віх

```mermaid
flowchart TD
  subgraph E1["Етап 1: сервер, сторінка запису, Android з голосовим агентом"]
    M11["1.1 Наскрізний зріз<br/>+ спайки S1–S4"]
    M12["1.2 Ядро домену"]
    M13["1.3 Публічні сторінки"]
    M14["1.4 Android без агента"]
    M15["1.5 AI-ядро й облік витрат"]
    M16["1.6 Голосовий агент в Android"]
    M17["1.7 Продакшн і пілот"]
  end
  subgraph E2["Етап 2: Telegram і SMS"]
    M21["2.1 Канальна платформа"]
    M22["2.2 TurboSMS"]
    M23["2.3 Telegram-бот"]
    M24["2.4 Mini App"]
    M25["2.5 Клієнтський агент"]
    M26["2.6 Охоронець"]
    M27["2.7 Запуск каналів"]
  end
  subgraph E3["Етап 3: Viber і веб-адмінка"]
    M31["3.1 Viber: точка рішення"]
    M32["3.2 Основа адмінки"]
    M33["3.3 Функції адмінки"]
    M34["3.4 Редактор лендінгу"]
    M35["3.5 Агент у вебі (опційно)"]
  end
  subgraph E4["Етап 4: Instagram і прийом оплати"]
    M41["4.1 Instagram 4a"]
    M42["4.2 Instagram 4b"]
    M43["4.3 Білінг майстрів"]
  end
  M11 --> M12
  M12 --> M13
  M12 --> M14
  M12 --> M15
  M14 --> M16
  M15 --> M16
  M13 --> M17
  M16 --> M17
  M17 --> M21
  M21 --> M22
  M21 --> M23
  M23 --> M24
  M21 --> M25
  M23 --> M25
  M25 --> M26
  M22 --> M27
  M24 --> M27
  M26 --> M27
  M27 --> M31
  M27 --> M32
  M32 --> M33
  M32 --> M34
  M33 --> M35
  M27 --> M41
  M41 --> M42
  M17 --> M43
```

**Паралельні потоки:**
- Після віхи 1.2 віхи 1.3 (WEB), 1.4 (AND) і 1.5 (AI) йдуть паралельно. Серверна частина realtime винесена в 1.2.11, тож AI-агент (1.5.5) не чекає Android-задач. Віха 1.6 потребує і 1.5.6, і Android-задач 1.4.1 та 1.4.7.
- На етапі 2 TurboSMS (2.2) і Telegram (2.3–2.4) теж паралельні. Telegram не чекає бота замовника: фейковий Bot API (2.3.6) робиться першим, на ньому приймаються 2.3.1–2.3.5 і 2.4.1–2.4.2. Охоронець (2.6) розробляється паралельно з клієнтським агентом (2.5), але увімкнути агента для реальних клієнтів можна лише після 2.6.
- Етап 3: Viber (3.1) не залежить від адмінки (3.2–3.4).
- Білінг (4.3) технічно залежить лише від етапу 1. Його можна почати раніше, якщо з'являться платні майстри.

**Критичний шлях етапу 1:** 1.1 (з 1.1.S1–S3) → 1.2 (з 1.2.11) → 1.5.1 → 1.5.2 → 1.5.5 → 1.5.6 (+ 1.5.4 і 1.5.7 для 1.6.7) → 1.6 → 1.7. На ньому лежить голосовий агент, тобто головна ідея продукту. Друга гілка, яка теж може стати критичною, — Android: 1.1.9 → 1.4.1 → 1.4.7 → 1.6.1/1.6.2. Обидві гілки мають зійтися до старту 1.6.

---

## 3. Етап 1 — сервер, сторінка запису, Android з голосовим агентом

**Результат етапу.**
- Перший майстер працює з розкладом у застосунку, зокрема голосом.
- Клієнти записуються через сторінку `example.ua/{slug}` і керують записом за посиланням.
- Облік собівартості AI працює, бекапи й моніторинг налаштовані.
- Telegram і SMS-нагадувань ще немає: це етап 2. SMS на етапі 1 можливі лише для OTP, якщо TurboSMS готовий.

### Віха 1.1 — Наскрізний зріз

**Мета віхи:** на staging майстер бачить у застосунку запис, який клієнт зробив через веб-сторінку. Розклад і послуги в цьому зрізі задаються сідером, ущільнення ще немає. Паралельно спайки знімають головні технічні ризики.

**1.1.1 Репозиторій `nails-server` і каркас** · OPS/BE · залежить від: — · ‖ 1.1.9, 1.1.10, спайки
- Laravel 13.45.0, Octane 2.26.0 на FrankenPHP 1.14.1 (PHP 8.5.13).
- Multi-stage Dockerfile з образами за digest (арх. 2.2); stage `ci`; entrypoint `php artisan optimize`.
- `compose.yaml` + `compose.dev.yaml`: PostgreSQL 19.0, `redis-queue` і `redis-cache` з різними політиками, Horizon, scheduler.
- Horizon одразу з усіма supervisor-ами, чергами й з'єднаннями арх. 9.4 (`fast`, `sms`, `ai-master`, `ai-bg`, `low`; `redis` і `redis-long`), щоб задачі наступних віх (наприклад, черга `media` у 1.3.1) не чекали AI-віхи.
- Caddyfile з роутингом за хостом.
- Pint 1.32.3, Larastan 3.16.0, Pest 5.3.7.
- GitHub Actions: `build-ci-image`, `quality`, `tests`, `build-push` у GHCR (дії за SHA, арх. 2.5).
- Renovate.
- Готово, коли:
  - `docker compose -f compose.yaml -f compose.dev.yaml up` (з каталогу `deploy/`) піднімає застосунок, `/up` повертає 200;
  - CI зелений на порожньому проєкті;
  - образ `ghcr.io/<owner>/nails-server:<sha>` публікується з `main`.

**1.1.2 Ролі БД і ядро тенантності** · BE · залежить від: 1.1.1
- `docker/postgres/initdb/01-roles.sql` з ролями `nails_migrator`, `nails_app`, `nails_ops` (арх. 5.1).
- `app_tenant_id()`, макрос `$table->tenantRls()`.
- `TenantContext` (`#[Scoped]`), `TenantDb::run`/`wrapRequest`, middleware `TenantFromToken`, `TenantFromSlug`, `TenantManual`; `TenantJob` + `RunAsTenant`; трейт `BelongsToTenant`.
- Запобіжники життєвого циклу Octane і черги; з'єднання `pgsql_audit`.
- Arch-тести: `set_config` лише в `Platform\Tenancy`, без static-стану, `env()` лише в `config/`.
- Готово, коли тести арх. 5.7 п. 2–6 зелені на тестових таблицях, а тест каталогу (п. 1) працює і падає на таблиці без RLS.
- Що саме зроблено й де лежить — арх. 5.1, 5.4 і 5.7, блоки «Як це реалізовано в задачі 1.1.2».

**1.1.3 Мінімальна схема для зрізу** · BE · залежить від: 1.1.2
- Що підключити до ядра тенантності з 1.1.2 (арх. 5.4):
  - модель `User` реалізує `TokenAuthenticatable` (через `HasApiTokens`), модель PAT — `TenantScopedToken`;
  - модуль Identity реєструє `MembershipResolver` замість заглушки `DenyAllMemberships`;
  - таблиці будуються макросами `tenantId()`, `tenantForeign()`, `tenantRls()` і `revokeFromApp()`;
  - глобальні таблиці додаються в allowlist `tests/Support/Tenancy/RlsCatalog.php`, а `tenants` там уже позначено як корінь (`tenantRls('id')`);
  - з `phpstan.neon` прибирається виняток `trait.unused` для `BelongsToTenant`.
- Таблиці (за арх. 4):
  - `tenants` — одразу з полями профілю й майбутнього каталогу (арх. 4.2): `city`, `address` (обидва nullable), `address_precision` (`exact`/`district`, за замовчуванням `exact`), `lat`/`lng` (`numeric(9,6)`, nullable), `show_in_catalog boolean NOT NULL DEFAULT false`, `contacts jsonb NOT NULL DEFAULT '{}'` (`phone_public`, `instagram_username`, `viber_url`); `users`, `tenant_memberships`, `personal_access_tokens` (+`tenant_id`, `device_id`, обов'язковий `expires_at`);
  - глобальні (без RLS, в allowlist тесту каталогу) `catalog_categories` і `catalog_services` за арх. 4.1: `code` unique, `name_uk`, `category_id`, `default_kind`, `synonyms text[]`, `position`, `is_active`; для `nails_app` лише `SELECT` (`REVOKE INSERT, UPDATE, DELETE`, арх. 5.1);
  - `staff`, `services` (лише `main`, але вже з `catalog_service_id` і `catalog_category_id` — nullable FK на глобальні таблиці з `ON DELETE RESTRICT`, індекс `(tenant_id, catalog_service_id)`), `schedule_templates` + `schedule_template_intervals`, `booking_rules` (дефолтний рядок);
  - `clients`, `appointments` (+ тригер `occupied`, `EXCLUDE`), `appointment_items`, `appointment_events`;
  - `consent_documents`, `client_consents`, `idempotency_keys`;
  - `action_log` (append-only, мінімальний набір полів).
- Розширення `btree_gist`, `pg_trgm`.
- Готово, коли:
  - міграції проходять під `nails_migrator`;
  - тест каталогу RLS зелений; FK `services → catalog_services` не порушує правила складених FK (воно стосується лише тенантних таблиць);
  - тест із двома з'єднаннями показує, що перетин активних записів одного майстра відсікається `23P01`;
  - новий тенант має `show_in_catalog = false` і порожні `contacts` (тест);
  - `INSERT`/`UPDATE` у `catalog_services` під `nails_app` падає (тест привілеїв арх. 5.7 п. 6).
- Що саме зроблено, де лежить і чим схема відрізняється від таблиць арх. 4.1–4.10 — арх. 4.12.

**1.1.4 Консольні команди для зрізу** · BE/OPS · залежить від: 1.1.3 · ‖ 1.1.5
- `tenant:create` (тенант, власник, членство, `staff`, дефолтні правила, тижневий шаблон-заглушка).
- `auth:login-code`, `consent:publish`, `catalog:seed` з повним стартовим довідником арх. 4.3.1 (дані в `database/seeders/data/catalog_uk.php`, upsert за `code`, прибрані позиції → `is_active = false`; пише через `pgsql_ops`, арх. 5.5).
- Сідер демо-тенанта для staging.
- Сервіс `ops` у compose під `nails_ops`; запис в `ops_audit_log`.
- Що вже дає 1.1.3 (арх. 4.12):
  - `nails_app` не може вставити тенанта, тож `tenant:create` пише через `pgsql_ops`;
  - перевірка slug — `TenantSlug::isValid()`;
  - дефолтний рядок `booking_rules` треба заповнити повністю: значень за замовчуванням у БД немає, і CHECK цього вимагає;
  - `consent:publish` вставляє нову версію під `nails_app`: змінювати опублікований текст не можна;
  - `catalog:seed` пише синоніми через `PostgresTextArray::format()`.
- Готово, коли на чистій БД однією командою з'являється тенант, на сторінку якого можна записатися, а всі виклики зафіксовано в `ops_audit_log`; повторний `catalog:seed` нічого не дублює, а тест даних сідера (унікальні коди, активна категорія в кожної послуги, нормалізовані синоніми) зелений.
- Що саме зроблено й де лежить — арх. 14.7, блок «Як це реалізовано в задачі 1.1.4». «Одна команда» — `docker compose run --rm ops demo:seed --owner-phone=…`. Версія в `consent:publish` — аргумент (`consent:publish 2026-12-06`), бо `--version` зайнята глобальною опцією Artisan.
- Тестовий акаунт для локальної розробки з ТЗ (демо-тенант сам під час підняття dev-стека, постійний код 000000 лише в `APP_ENV=local`) у 1.1.4 не входив — це окрема задача 1.1.12.

**1.1.5 AvailabilityEngine v0** · BE · залежить від: 1.1.3 · ‖ 1.1.4
- `workIntervals` з тижневого шаблону (без винятків), зайнятість із буферами, сітка, хвіст впритул, мінімальний час, горизонт. Аудиторії `CLIENT` і `STAFF`. Без ущільнення.
- Перетворення в UTC через Carbon із tz.
- Готово, коли кейси арх. 6.6 «послуга 90 хв з `ba` = 15», «мінімальний час» і «горизонт» зелені, а з вимкненим ущільненням кейс 6 повертає очікуваний результат.
- Що саме зроблено, де лежить і чого ще немає — арх. 6.7. «Мінімальний час» у v0 перевірено без ущільнення (13:00–17:00); з N = 3 (13:00, 14:00, 15:00) він зелений з 1.2.4 (арх. 6.8).

**1.1.6 Публічний API v0** · BE · залежить від: 1.1.4, 1.1.5
- `tenant_id_by_slug()` (`SECURITY DEFINER`) і реалізація `TenantSlugResolver` на ній (замість заглушки `NoTenantSlugs` з 1.1.2) для middleware `tenant.slug`.
- `GET /api/public/v1/{slug}/availability/days|slots`.
  - Що вже дає 1.1.5: `AvailabilityEngine::slots()` (арх. 6.7) у транзакції тенанта; `days` — дати з непорожнім `starts`. Повторна перевірка слоту під lock викликає той самий рушій без кешу.
- `POST /api/public/v1/{slug}/bookings`: `Idempotency-Key` (`ON CONFLICT DO SELECT`), нормалізація телефону (`propaganistas/laravel-phone`, `phone:UA,mobile`), пошук або створення клієнта, згода, advisory locks, повторна перевірка слоту, 409 з трьома альтернативами.
- Turnstile siteverify з тестовими ключами.
- Що вже дає 1.1.4: опублікований текст згоди (`consent_documents`, `consent:publish`) з плейсхолдерами `{{tenant_legal_name}}`, `{{tenant_privacy_url}}` — рендер і `rendered_sha256` робить ця задача; демо-тенант для перевірок — `demo:seed`.
- Відповіді `problem+json`.
- Що вже дає 1.1.8 (арх. 7.12): `ProblemRenderer` уже віддає `problem+json` для всіх `/api/*`; власні коди (`slot_taken`, `idempotency_key_reuse`, `contact_master`) — підкласи `Platform\Http\Problems\ApiProblem` з `STATUS` і `CODE`. Період `from`/`to` перевіряє `Platform\Http\Requests\LocalDateRangeRequest`. Маршрути додаються в `routes/api.php`, Scramble документує їх сам; після змін — `php artisan scramble:export` і коміт `openapi/openapi.json`.
- Готово, коли:
  - паралельні POST на один слот дають один 201 і один 409;
  - повтор із тим самим ключем повертає збережену відповідь, а з іншим тілом — 422 `idempotency_key_reuse`;
  - запит до slug тенанта A не бачить даних B.
- Що саме зроблено, де лежить і чим v0 відрізняється від арх. 7.5 — арх. 7.13. Коротко: `staff` можна не вказувати лише в соло (кілька майстрів без вибору — 422), додаткові послуги приймаються лише порожніми, невдалий Turnstile — 422 `errors.turnstile_token`, недоступний siteverify — 503 `service_unavailable`. Окрім плану зроблено: `GET /{slug}/consent`, ліміти публічних `GET` і `POST` на IP (арх. 7.10), `contact_master` для клієнта з `blocked_at` з аудитом через `pgsql_audit`, генерація коду керування записом (`manage_url`). Гонки перевіряє `BookingRaceTest` справжніми паралельними процесами.

**1.1.7 Сторінка запису v0** · WEB · залежить від: 1.1.6
- Blade `/{slug}/book` з bootstrap-JSON.
- Острівець Preact 11.3.0 (TSX, Vite 8.4.1, Tailwind 4.3.5): послуга → календар днів → вікна → ім'я, телефон з маскою `+380`, згода → «Готово».
- Обробка 409 і 422.
- Мобільна верстка за прототипом.
- Що вже дає 1.1.6 (арх. 7.13): `GET /api/public/v1/{slug}/availability/days|slots`, `GET /{slug}/consent`, `POST /{slug}/bookings`; sitekey — `config('services.turnstile.site_key')` (у dev — тестовий `1x00000000000000000000AA`), базовий URL — `config('app.public_url')`. У bootstrap: послуги (`is_bookable_online`, не `addon`), майстер, версія згоди (`ConsentTexts`). Кожна нова спроба запису — новий `Idempotency-Key` (UUID), той самий — лише для повтору після обриву зв'язку. Окрім 409 і 422 обробити 503 `service_unavailable` (Turnstile) і 422 з `errors.turnstile_token` (скинути віджет). `manage_url` веде на `/b/{code}`, сторінка якого з'явиться в 1.3.3.
- Готово, коли:
  - Playwright-сценарій запису в мобільному viewport проходить на dev і staging;
  - розмір JS острівця виводиться в CI (поріг 30 КБ gzip поки як попередження).
- Що саме зроблено, де лежить і чим v0 відрізняється від прототипу й арх. 11.4 — арх. 11.9. Коротко: маршрут у `routes/public.php` (група `public` без сесії й cookies), bootstrap — `Booking\Http\Resources\BookingPageBootstrap`, острівець — `resources/js/booking`, тема — `resources/css/public.css`; посилання біля чекбокса відкриває текст згоди (сторінки `/{slug}/privacy` ще немає), обіцянки нагадувань у текстах немає (нагадування — етап 2); вибір майстра з'являється, лише якщо майстрів кілька. Playwright — `tests/e2e/booking.spec.ts` (dev: `E2E_BASE_URL=http://localhost:8080 npx playwright test`), у CI — джоб `e2e-public`; розмір — `npm run size` у джобі `quality` (21,8 КБ gzip). Окрім плану: unit-тест кодів операторів (`config/booking.php`), кеш `immutable` для `/build/assets/*` у Caddy. Прогін на staging — після 1.1.10.

**1.1.8 API майстра v0** · BE · залежить від: 1.1.3 · ‖ 1.1.5–1.1.7
- `POST /api/v1/auth/token` (консольний код), `POST /auth/logout`, `GET /me`.
- `GET /appointments?from&to`, мінімальний `GET /calendar`.
- `X-App-Version` + 426; `dedoc/scramble` → `openapi.json` і CI-джоб `openapi`.
- Що вже дає 1.1.3 (арх. 4.12):
  - токен видає `User::createTenantToken()`;
  - `auth:sanctum` + `tenant.token` разом з `ActiveMembershipResolver` уже перевірено тестом;
  - лишається вирішити, як часто оновлювати `last_used_at` (зараз — на кожному запиті) разом із ковзним строком дії.
- Що вже дає 1.1.4: код від `auth:login-code` перевіряє `App\Modules\Identity\Support\LoginCodes::verify($phoneE164, $code)` (одноразовий, до 5 спроб), телефон нормалізує `App\Platform\Support\PhoneNumber::normalizeUaMobile()`.
- Готово, коли:
  - токен тенанта A отримує 0 записів тенанта B;
  - прострочений токен дає 401;
  - OpenAPI згенеровано й закомічено.
- Що саме зроблено, де лежить і чим відповіді відрізнялися від первинних припущень Android — арх. 7.12. `nails-android/docs/api-contract-v0.md` після рев'ю віхи 1.1 описує фактичні відповіді сервера. Рішення щодо `last_used_at`: пишеться не частіше ніж раз на 15 хв слухачем `RenewStaffToken`, він же продовжує строк дії. Окрім плану зроблено: `problem+json` для всіх `/api/*` (`Platform\Http\ProblemRenderer`), ліміт `POST /auth/token` 10/15 хв на IP, спрощена видимість у студії, маскування ПД і секретів у журналах (`SecretRedactor`, загальний критерій 7).

**1.1.9 Каркас `nails-android`** · AND · залежить від: 1.1.S3 (збірка), 1.1.8 (API; до його готовності — mock-сервер) · ‖ 1.1.1–1.1.8
- Репозиторій, `build-logic`, `libs.versions.toml` (арх. 2.4), `dependencyLocking`, wrapper 9.9.3 з `distributionSha256Sum`.
- Модулі `:core:model`, `:core:network`, `:core:datastore` (Tink), `:core:data` (сесія й репозиторії, спільні для входу і «Сьогодні»), `:core:designsystem` (тема Material 3: кольори, типографіка, форми й відступи токенами, арх. 1.5), `:feature:auth`, `:feature:schedule`.
- Екрани: «Вхід» (телефон + код) і «Сьогодні» (список записів дня онлайн, pull-to-refresh, свайп між днями).
- CI: lint, unit, `assembleDebug`; дії (`actions/setup-java`, `gradle/actions`…) закріплено за SHA після перевірки версій.
- Готово, коли debug-APK на пристроях з Android 10 і Android 14+ входить за кодом від `auth:login-code` і показує записи staging.
- Стан після рев'ю віхи 1.1 (2026-12-06): **критерій не виконано.**
  - Застосунок жодного разу не запускався ні на пристрої, ні в емуляторі: на машині розробки немає емулятора, system image і AVD. Встановлення в спільний Android SDK (`~/Library/Android/sdk`) потребує дозволу власника машини: спробу в межах задачі заблоковано. Staging теж немає (1.1.10).
  - Що зроблено: lint, unit-тести й `assembleDebug` зелені. Сумісність із сервером перевіряє `ServerContractV0Test` на записаних відповідях dev-сервера. 403 `no_active_membership` має окремий текст.
  - Що лишилося: прогін на Android 10 і 14+, зокрема Tink з Android Keystore. Підійде фізичний телефон або емулятор: `emulator` і `system-images;android-29;default;arm64-v8a` та `system-images;android-34;default;arm64-v8a` з SDK Manager. Проти dev-сервера — емулятор із базовим URL `http://10.0.2.2:8080/` за замовчуванням, або телефон з `adb reverse tcp:8080 tcp:8080` і `-Pnails.apiBaseUrl.debug=http://localhost:8080/`. Код дає `docker compose run --rm ops auth:login-code +380501111111`, записи alpha є на 2026-12-07. Після 1.1.10 — повторити на staging.
- Прогін на пристрої (2026-12-06): **Android 16 — перевірено, Android 10 і staging — ні; критерій виконано частково.**
  - Пристрій: Xiaomi 2412DPC0AG, HyperOS 3, Android 16 (SDK 36), arm64-v8a, темна тема. Debug-APK з `-Pnails.apiBaseUrl.debug=http://127.0.0.1:8090/` проти локального сервера з поточного `main` `nails-server` (окремий compose-проєкт, `adb reverse tcp:8090 tcp:8090`), демо-тенант з `demo:seed`, записи — через публічний API.
  - Працює: холодний старт без падінь (≈ 0,6 с); «Вхід» — перевірка 9 цифр номера, неправильний код дає «Неправильний номер або код…», брак зв’язку — «Немає зв’язку із сервером…», правильний код від `auth:login-code` входить; «Сьогодні» показує записи сервера; свайп між днями (вчора, завтра, порожній день, кнопка «Сьогодні»); перезапуск і оновлення APK зберігають сесію (Tink + Android Keystore); поворот екрана; вихід («Ще» → «Вийти», `POST auth/logout` 204). У logcat застосунку винятків і падінь немає.
  - Знайдено й виправлено (коміти в `nails-android` `main`, з тестами): після першого входу `GET /me` скасовувався разом із ViewModel екрана входу, і «Ще» до перезапуску показувало «Майстер · Мій кабінет» (а студія — режим соло); неправильний 6-значний код показував під полем «Код має містити 6 цифр». Після виправлення обидва сценарії перевірено на телефоні.
  - Не перевірено: Android 10 (пристрою немає), staging (1.1.10), світла тема на пристрої. Керування телефоном через `adb input` заборонене налаштуванням безпеки HyperOS, тож дотики на екрані робив замовник, а перевірка йшла за uiautomator dump, знімками й logcat; індикатор pull-to-refresh на знімок не потрапив (за журналом запити оновлення є).

**1.1.10 Staging на сервері** · OPS · залежить від: сервер і Cloudflare від замовника (Z1–Z3; домен бажаний) · ‖ з усім
- Debian 13; Docker Engine 29.10.1 і Compose 5.8.1, закріплені через apt preferences.
- Користувач `deploy` з обмеженим sudo.
- `cloudflared` 2026.12.0 з токеном тунелю. Поки домену немає — тимчасовий хост (quick tunnel або піддомен наявного домену).
- Env-файли з правами 600, `deploy.sh` v0 (pull → migrate → up → health), деплой із CI після `build-push`.
- Готово, коли:
  - staging відкривається по HTTPS через тунель, вхідних портів на сервері немає (перевірено скануванням), а деплой за SHA відбувається з CI;
  - realtime через тунель (перенесено з 1.1.S1 і 1.2.11): підписка на `subscribe_url` тримається ≥ 10 хв без обривів, а подія `calendar.changed` з Horizon після зміни запису доходить до тестового SSE-клієнта (curl або OkHttp) на staging за ≤ 1 с. Доки це не пройдено, 1.1.S1 і 1.2.11 лишаються «виконано, крім staging».
- Від 1.1.S1 і 1.2.11 (арх. 7.7, `nails-server/docs/spike-1.1.S1.md`): у `env/app.env` — `MERCURE_URL=http://app:8080/.well-known/mercure`, `MERCURE_PUBLIC_URL=https://<staging>/.well-known/mercure` і два ключі (`openssl rand -base64 48`), ті самі для `app` і `horizon`; `CADDY_TRUSTED_PROXIES` — CIDR мережі `backend`. Перевірити те, що спайк не зміг локально: підписка (`POST /api/v1/realtime/token` → `curl -N` на `subscribe_url` з Bearer) через тунель тримається ≥ 10 хв без обривів (heartbeat 25 с), подія після зміни запису приходить за ≤ 1 с (Cloudflare не буферизує `text/event-stream`). Якщо тунель обриває чи буферизує потік — запасний план арх. 7.7.

**1.1.11 Приймання зрізу** · QA · залежить від: 1.1.6–1.1.10
- Сценарій:
  1. оператор створює тенант;
  2. клієнт із телефона записується на `/{slug}/book`;
  3. майстер у застосунку оновлює екран і бачить запис;
  4. другий тенант цього запису не бачить.
- API-частину сценарію автоматизовано в CI.
- Готово, коли сценарій пройдено на staging разом із замовником.
- Стан після рев'ю віхи 1.1 (2026-12-06):
  - API-частину автоматизовано: `nails-server/tests/Feature/Acceptance/SliceAcceptanceTest.php`, CI-джоб `tests`. Тест іде одним ланцюжком: `demo:seed` для двох тенантів → bootstrap `/{slug}/book` → `days`/`slots` → `POST bookings` → `auth:login-code` → `POST /api/v1/auth/token` → `GET /api/v1/appointments` (запис є) → токен другого тенанта запису не бачить, навіть із фільтром `staff` першого. Браузерну частину перевіряє `e2e-public` (Playwright).
  - Не виконано: staging (1.1.10, чекає Z1–Z3), прогін застосунку на Android 10 і на staging (1.1.9; Android 16 проти локального сервера пройдено 2026-12-06) і приймання із замовником.

**1.1.12 Тестовий акаунт для локальної розробки** · BE/OPS · залежить від: 1.1.4, 1.2.5 · додано після рев'ю віхи 1.2 (вимога ТЗ, блок уточнень, не потрапила в план)
- Демо-тенант `demo` з номером власника +380501234567 створюється сам під час підняття dev-стека: послуги, графік і записи на найближчі дні.
- Постійний код входу `000000` працює лише при `APP_ENV=local`; у production і staging його неможливо ввімкнути (перевірка в коді плюс тест).
- Готово, коли:
  - `docker compose -f compose.yaml -f compose.dev.yaml up` на чистих томах дає тенант `demo` із записами на найближчі робочі дні, а повторний `up` нічого не дублює;
  - вхід у застосунок і `POST /api/v1/auth/token` з `0501234567` і `000000` працюють у dev без `auth:login-code`;
  - тест показує, що в оточеннях `production`, `staging` і `testing` постійний код відхиляється.
- Стан (2026-12-07): **виконано локально** (локальний коміт у `main` `nails-server`; PR, рев'ю й CI на GitHub — після появи віддаленого репозиторію). Що зроблено й де лежить — арх. 7.3 і 14.7. Коротко:
  - сервіс `setup` (`deploy/compose.dev.yaml`) після міграцій запускає `demo:seed --owner-phone="$LOCAL_LOGIN_PHONE" --appointments`; нова опція `--appointments` (`Ops\Support\DemoAppointments`) через `CreateStaffAppointment` додає записи о 10:00, 12:30 і 15:00 на три найближчі робочі дні, якщо майбутніх записів немає (і для наявного тенанта: через тиждень наступний `up` додасть нові);
  - `LoginCodes::verify()` приймає постійний код через `Identity\Support\LocalLoginCode`: `LOCAL_LOGIN_PHONE`/`LOCAL_LOGIN_CODE` задано лише в `deploy/env/dev.env`, умову `APP_ENV=local` перевіряє код; `phpunit.xml` скидає ці змінні;
  - тести: `LocalLoginCodeTest` (вхід кодом у кабінет із 9 записами; 422 у `production`, `staging`, `testing`; лише свій номер; код не з 6 цифр ігнорується; одноразові коди діють), `DemoSeedCommandTest` (дні, час, клієнти, ідемпотентність), `DeployComposeTest` (`setup` запускає `demo:seed` після міграцій; `LOCAL_LOGIN_*` лише в `dev.env`);
  - перевірено на окремому dev-стеку з чистими томами: `setup` створив тенант і 9 записів, повторний `setup` нічого не додав, `POST /auth/token` з `000000` повернув токен, `GET /appointments` — 9 записів;
  - на staging демо-тенант, як і раніше, входить кодом з `auth:login-code`;
  - не перевірено: вхід кодом `000000` у самому застосунку на пристрої (емулятора на машині розробки немає); застосунок шле той самий `POST /api/v1/auth/token`, перевірений curl і тестом.

**Спайки віхи 1.1** (паралельно з основними задачами; висновок — короткий документ і правка архітектури):

| ID | Що перевірити | Готово, коли | Залежить від |
|---|---|---|---|
| **1.1.S1** | Mercure у FrankenPHP 1.14.1 + публікація HTTP POST із JWT (`web-token/jwt-library` 4.3.1, без `symfony/mercure`, арх. 2.1): формат claims JWT підписника, Bearer з OkHttp SSE, cookie для вебу, публікація з Horizon через HTTP, директива heartbeat, з'єднання через Cloudflare Tunnel ≥ 10 хв без обривів, приватні топіки, ізоляція | Обрано Mercure або запасний варіант (SSE з Redis Streams в Octane, long-poll); арх. 7.7 оновлено | 1.1.1, 1.1.10 |
| **1.1.S2** | OpenRouter STT і `laravel/ai`: m4a → `elevenlabs/scribe-v2` і `deepgram/nova-3`, `language`, `keyterms`, `verbose_json`, `usage.cost` (валюта, наявність), `X-Generation-Id`; передача provider options (`models[]`, `provider{zdr, data_collection, max_price, require_parameters}`, `user`) і `usage.cost` із `raw` кроку агента; налаштування акаунта «лише ZDR»; `supported_parameters` ZDR-ендпоінтів кожної моделі ланцюжків арх. 8.4 і що повертає OpenRouter, коли за `require_parameters` ендпоінта немає (свідомо надісланий непідтримуваний параметр); `temperature` в STT | Висновок і оновлення арх. 8.2–8.4 і 19. Запит кожної ролі з параметрами, зібраними з `supported_parameters`, проходить з `require_parameters: true` на основній і кожній запасній моделі; жоден запит не містить `temperature` для моделей без його підтримки; поведінку при «немає ендпоінтів» записано | ключ OpenRouter `bench` (Z5) |
| **1.1.S3** | Збірка Android: AGP 9.5.3 + вбудований Kotlin 2.5.0 + KSP 2.3.15 + Hilt 2.61 + Room 3.0.3; `./gradlew buildEnvironment`; Robolectric 4.18.1 з `sdk=36` | Збірка й тести проходять або обрано запасний варіант (Kotlin 2.4.21 + AGP ≤ 9.3.1 / Koin 4.2.2); арх. 2.4 оновлено | — |
| **1.1.S4** | pgBackRest 2.60.1 з PG 19.0: `stanza-create`, `check`, backup/restore у тестовий репозиторій | `pgbackrest check` проходить; відомі обмеження записано | 1.1.1 |

- Стан 1.1.S1 (2026-12-07): **виконано локально, крім перевірки через Cloudflare Tunnel** (локальний коміт у `main`; висновок — `nails-server/docs/spike-1.1.S1.md`, арх. 7.7 оновлено). **Обрано вбудований хаб Mercure**, запасний варіант не потрібен. Коротко:
  - у FrankenPHP 1.14.1 — Mercure **1.1.7** (протокол 1.x): токени — RFC 9068 (`typ: at+jwt`) з `authorization_details`, підписка — `match=`/`match_urlpattern=`, директиви — блок `issuer`; `web-token/jwt-library` 4.3.1 підписує токени, які хаб приймає; стару схему `mercure.subscribe` хаб не застосовує;
  - перевірено на dev-стеку: Bearer з curl і **OkHttp 5.5.1 SSE**, cookie, публікація з контейнера `horizon` через HTTP, heartbeat 25 с, з'єднання 11,5–14 хв без обривів, приватні топіки, ізоляція тенантів і майстрів, відмови для чужого/простроченого токена, `aud`, `iss`, `typ`, `alg: none`;
  - знахідки, що змінили конфігурацію: без `name` хаб не стартує (маршрут PHP у Caddyfile імпортовано двічі); типовий `write_timeout` 600 с рвав би з'єднання кожні 8–10 хв (тепер `0s`, межа — `exp` токена); `resource_identifier` треба закріпити, інакше `aud` залежить від адреси запиту; сон порожньої черги Horizon (3 с) — головна затримка події (тепер `sleep: 1` у `fast`, затримка 0,1–0,4 с);
  - **не виконано:** з'єднання через Cloudflare Tunnel ≥ 10 хв і відсутність буферизації `text/event-stream` на Cloudflare — staging і тунелю ще немає; перевірку перенесено в 1.1.10.
- Стан 1.1.S2 (2026-12-07): **частково — лише те, що можна без ключа OpenRouter (Z5)**, разом із 1.5.2; висновок — `nails-server/docs/spike-1.1.S2.md`, арх. 8.2–8.4, 8.12, 19 оновлено. Зроблено: розбір коду `laravel/ai` 1.5.0 (middleware кроку, `raw`, повтори й помилки SDK), звірка з документацією OpenRouter (STT: `usage.cost` у доларах, `X-Generation-Id`, `keyterms`, `verbose_json`; у STT немає `require_parameters` і `models[]`), аналіз відкритого каталогу: ідентифікатори всіх моделей є; **з «лише ZDR» ланцюжки 8.4 не проходили** (Luna/Terra — лише Azure без `max_tokens`, Gemini — жодного ендпоінта без Safety Retention) — ланцюжки змінено; у Nova-3 немає `timestamp_granularities`, `temperature` немає в жодній STT-моделі. **Не виконано:** жодного запиту з ключем — проходження ролей на основній і запасних моделях, відповідь «немає ендпоінтів», `max_tokens` ↔ `max_completion_tokens`, живі `usage.cost`/`words`, налаштування акаунта; команди для перевірки — у висновку (`ai:smoke <slug> [--role] [--audio] [--probe]`).

### Віха 1.2 — Ядро домену

**Мета віхи:** повна модель послуг, розкладу, правил, записів і клієнтів з алгоритмом слотів за ТЗ (ущільнення, комбо, додаткові послуги, студія) і повними тестами ізоляції.

**1.2.1 Каталог і послуги** · BE · залежить від: 1.1.3 · ‖ 1.2.2, 1.2.3, 1.2.6, 1.2.7, 1.2.9
- Глобальні `catalog_categories` і `catalog_services` та їхній сідер уже є з 1.1.3 і 1.1.4. Тут — `GET /catalog/services` (активні позиції за категоріями, з `default_kind`) і створення послуги «з довідника» або кастомної: для позиції довідника сервер заповнює `catalog_service_id` і `catalog_category_id`, назву, ціну й тривалість майстер задає сам; кастомна послуга має `catalog_service_id = NULL` і необов'язкову категорію (арх. 4.3, 4.3.1).
- `services` (`main`/`addon`/`combo`), `service_combo_items`, `service_addons`, `staff_services`, `service_aliases`.
- API послуг (арх. 7.4), подія `ServicesChanged`.
- Готово, коли:
  - CRUD покрито тестами;
  - послуга з довідника й кастомна послуга створюються, редагуються й показуються однаково; деактивована позиція довідника не пропонується в `GET /catalog/services`, а наявні послуги з нею працюють далі (тест);
  - перевизначення ціни й тривалості для майстра впливає на `serviceSpec`;
  - нова послуга в студії вмикається всім майстрам.
- Стан (2026-12-07): **виконано локально** (локальний коміт у `main`; PR, рев'ю й CI на GitHub — після появи віддаленого репозиторію). Що зроблено й де лежить — арх. 7.16. Коротко:
  - схема `service_combo_items`, `service_addons`, `staff_services`, `service_aliases` (складені FK, RLS, тест каталогу); `staff_services` зберігає лише відмінності, тож нова послуга вмикається всім майстрам, зокрема доданим пізніше;
  - API: `GET /catalog/services`, `GET/POST /services`, `GET/PATCH/DELETE /services/{id}`, `PUT /services/{id}/{combo-items,addons,aliases}`, `GET/PUT /staff/{id}/services` (останній — з групи «Персонал», бо перевизначення потрібні 1.4.4); змінює лише власник;
  - Actions `CreateService`, `UpdateService`, `DeleteService`, `SetComboItems`, `SetServiceAddons`, `SetServiceAliases`, `SetStaffServices`: `action_log`, `calendar_version++`, подія `ServicesChanged` → purge `/{slug}`, `/book`, `/tg`;
  - `ServiceDirectory::forStaff()` — `serviceSpec` майстра в рушії слотів, у вікнах сторінки запису й у самому записі;
  - рішення понад план: тип послуги не змінюється; складову живого комбо не видалити (новий код 409 `service_in_use`); довідникові списки без пагінації; ідентифікатори в шляху — UUID у нижньому регістрі;
  - не зроблено в межах задачі: ціни за майстром на картці сторінки запису (1.3.2), «будь-який майстер» з урахуванням того, хто виконує послугу (1.2.4), скидання словника STT за `ServicesChanged` (AI-віха).

**1.2.2 Розклад** · BE · залежить від: 1.1.3 · ‖ 1.2.1, 1.2.3
- Версії тижневого шаблону (`EXCLUDE` по `daterange`), кілька інтервалів і перерв на день.
- `schedule_exceptions` у чотирьох режимах + `schedule_exception_intervals`.
- API розкладу, `GET /calendar` з ефективними інтервалами по днях. Календар v0 уже є з 1.1.8 (`Scheduling\Availability\StaffCalendar`, арх. 7.12): лише тижневий шаблон через `WorkIntervals::dayPlan()`; сюди додаються винятки.
- Ексклюзивний advisory-lock `key(tenant, staff, 'schedule')` на **будь-яку** мутацію розкладу: шаблони й винятки всіх режимів (арх. 6.5); `calendar_version++` у тій самій транзакції; подія `ScheduleChanged`.
- Готово, коли:
  - тести `workIntervals` покривають усі режими винятків, «пізніший виняток має пріоритет», DST 2027-03-28 і 2027-10-31;
  - приклад «наступного тижня працюю пн, ср, чт…» дає окремий виняток на кожну дату (арх. 4.4), а вимкнений день винятку не отримує й лишається за шаблоном;
  - тест: створення винятку чекає на спільний lock паралельного запису на ту саму дату.
- Стан (2026-12-07): **виконано локально** (локальний коміт у `main`; PR, рев'ю й CI на GitHub — після появи віддаленого репозиторію). Що зроблено й де лежить — арх. 7.17. Коротко:
  - схема `schedule_exceptions` і `schedule_exception_intervals` (складені FK, RLS, тест каталогу; замість `created_by` — `created_by_type` і `created_by_user_id`, `plan_item_id` — AI-віха);
  - `WorkIntervals` з винятками й `EffectiveSchedule` — одне джерело робочого часу для рушія вікон і `GET /calendar`; пізніший виняток (`created_at`, `id`) має пріоритет;
  - API: `GET/PUT /staff/{id}/schedule/templates` (нова версія з `valid_from`, попередня закривається, майбутні замінюються), `GET/POST /staff/{id}/schedule/exceptions`, `PATCH/DELETE …/{exception}` (`If-Match`); власник — будь-якого майстра, майстер — свій графік;
  - Actions `SetWeeklyTemplate`, `CreateScheduleException`, `UpdateScheduleException`, `DeleteScheduleException`: ексклюзивний `key(tenant, staff, 'schedule')`, `action_log`, `calendar_version++`, подія `ScheduleChanged` (без purge — розкладу в кешованому HTML немає);
  - тести: усі режими, пріоритет, DST 2027-03-28 і 2027-10-31 (`WorkIntervalsExceptionsTest`); приклад «пн, ср, чт…» — окремий виняток на кожну дату, вимкнений день лишається за шаблоном; гонки в обидва боки (`ScheduleRaceTest`): виняток чекає запис, що тримає спільний lock, а запис, що дочекався винятку, отримує 409.

**1.2.3 Правила запису** · BE · залежить від: 1.1.3 · ‖ 1.2.1, 1.2.2
- Дефолтний рядок + періоди (`EXCLUDE`), ефективні правила на дату з успадкуванням `NULL`.
- API `/booking-rules` і `/booking-rules/periods`; подія `BookingRulesChanged`.
- Будь-яка зміна правил і періодів бере ексклюзивний `key(tenant, 'rules')`, `calendar_version++` у тій самій транзакції (арх. 6.5).
- Готово, коли тести успадкування й неперетину періодів зелені, а зміна правил серіалізується з паралельним записом.
- Стан (2026-12-07): **виконано локально** (локальний коміт у `main`; PR, рев'ю й CI на GitHub — після появи віддаленого репозиторію). Що зроблено й де лежить — арх. 7.18. Коротко:
  - `EffectiveRules` → `BookingRulesTimeline`: дефолт + непорожні поля періоду дати; рушій вікон бере буфери, крок, мінімальний час і горизонт кожної дати, `BookingRules::confirmationMode($date)` — режим підтвердження дати; bootstrap сторінки запису лишається на загальних правилах;
  - API: `GET/PUT /booking-rules`, `GET/POST /booking-rules/periods`, `PATCH/DELETE /booking-rules/periods/{id}` (`If-Match`); змінює лише власник; нагадування — лише в загальних правилах; період без жодного правила й перетин періодів — 422;
  - Actions `UpdateBookingRules`, `Create|Update|DeleteBookingRulesPeriod`: ексклюзивний `key(tenant, 'rules')`, `action_log`, `calendar_version++`, подія `BookingRulesChanged` → purge `/{slug}/book`, `/{slug}/tg`;
  - рішення понад план: горизонт рахується за правилами самої дати (`continue` замість `break` у псевдокоді арх. 6.2);
  - тести: успадкування (`BookingRulesTimelineTest`), неперетин і валідація (`BookingRulesTest`), правила дати у вікнах і статусі запису, гонки в обидва боки (`BookingRulesRaceTest`).

**1.2.4 AvailabilityEngine — повна версія** · BE · залежить від: 1.2.1, 1.2.2, 1.2.3
- Винятки; ущільнення в робочих хвилинах (`compact`, `gap`); `recommended` для `STAFF`; комбо й додаткові. Винятки розкладу й правила дати (буфери, крок, мінімальний час, горизонт за періодом) рушій уже бере з 1.2.2 і 1.2.3 (`EffectiveSchedule`, `EffectiveRules`, арх. 7.17, 7.18); гонку «вихідний проти клієнтського запису» для одного майстра покриває `ScheduleRaceTest` — сюди лишається студія з кількома кандидатами.
- «Будь-який майстер» з `mergeByTime` і призначенням (арх. 6.4).
- `exclude_appointment_id` для перенесення в `availability()` і `compact()` (арх. 6.2).
- Кеш `avail:{tenant}:{calendar_version}:…` у `redis-cache`; інкремент `calendar_version` у транзакції зміни, перевірка під lock — без кешу (арх. 6.5).
- Блокування в єдиному порядку (правила → майстри за `staff_id` → дати), `40P01` → 409. Уже є з 1.1.6 (арх. 7.13): `Platform\Tenancy\TenantLocks::forBooking()` (приймає список майстрів і дат) і `Booking\Actions\CreateAppointment` з `SAVEPOINT` і `23P01`/`40P01` → 409 для одного майстра; сюди додається цикл за кандидатами (арх. 6.4) і альтернативи для «будь-якого».
- Готово, коли:
  - усі кейси арх. 6.6 (1–7 і додаткові, зокрема перенесення з власним записом) зелені;
  - property-based інваріанти виконуються на ≥ 1000 випадкових днів;
  - тести гонок зелені: один слот, студія «будь-який майстер» (без дедлоку й 500), «вихідний» проти клієнтського запису (ніколи не тихий запис).
- Стан (2026-12-07): **виконано локально** (локальний коміт у `main`; PR, рев'ю й CI на GitHub — після появи віддаленого репозиторію). Що зроблено й де лежить — арх. 6.8. Коротко:
  - ущільнення в робочих хвилинах (`Scheduling\Availability\Compaction`: `gap`, `compact`) за правилами кожної дати — `compaction_enabled` і `compaction_slots` налаштовуються загально й на періоди; для майстра — уся сітка з `recommended` (вікна, які бачать клієнти: мінімальний час, горизонт, ущільнення); приклад ТЗ — окремим тестом через клієнтський API (`tests/Feature/PublicApi/CompactionTest.php`);
  - вибір: основна послуга чи комбо + до 10 додаткових (`service_addons`), тривалість і ціна — як у майстра; комбо лише майстру, що виконує кожну складову; перевірка вибору одна для вікон, запису й API майстра — новий контракт `Scheduling\Contracts\BookingTargets` (422 з полем `service`/`addons`/`staff`);
  - «будь-який майстер»: злиття за часом і призначення `gap` → заброньовані хвилини дня → `position` (арх. 6.4); для клієнта — у студії з `allow_any_staff` на дату; `CreateAppointment` бере lock-и на всіх кандидатів (дедлок на них — 409), перевіряє під lock без кешу й пробує майстрів за порядком у `SAVEPOINT`; альтернативи для «будь-якого»;
  - `exclude_appointment_id` у рушії й `StaffOccupancy` (перенесення — 1.2.5 і 1.3.3);
  - кеш `avail:{tenant}:{calendar_version}:…` у `redis-cache` лише для показу (`AvailabilityCache`): `now` округлюється вгору до хвилини й входить у ключ, у сховищі — лише масиви (`cache.serializable_classes = false`), TTL `AVAILABILITY_CACHE_TTL` (300 с);
  - понад план: `GET /api/v1/availability` (аудиторія `STAFF`, `recommended`, `staff=any` для власника, видимість у студії) — його чекають 1.4.2 і агент; публічні `availability/days|slots` і `POST bookings` приймають `addons[]`/`addon_ids[]` і «будь-якого», у відповідях — `addon_ids`, `price_is_from`, `addons`;
  - тести: кейси 1–7 і додаткові кейси арх. 6.6, property-based інваріанти на 1500 випадкових днях (`AvailabilityPropertiesTest`), гонки студії «будь-який майстер» і «вихідний» проти запису «будь-якого» в обидва боки (`AnyStaffRaceTest`), кеш (`AvailabilityCacheTest`);
  - не зроблено в межах задачі: запис майстром і перенесення (повторна перевірка з `exclude_appointment_id`) — 1.2.5; острівець з додатковими, комбо й «будь-яким» — 1.3.2; кілька окремих основних послуг в одному записі майстром [П] — у виборі поки одна основна послуга чи комбо.

**1.2.5 Записи: дії та API майстра** · BE · залежить від: 1.2.4
- Actions `CreateAppointment`, `Confirm`, `Decline`, `Cancel`, `Complete`, `NoShow`, `Reschedule`, `RestoreAppointment` з перевіркою переходів статусів (арх. 4.6). `CreateAppointment` для клієнтського запису (CLIENT) уже є з 1.1.6 (арх. 7.13): lock-и, повторна перевірка, `appointment_events`, `action_log`, `calendar_version++`; сюди додається аудиторія STAFF з `outside_hours`.
- `outside_hours` з явним підтвердженням; `appointment_events` і `action_log` для кожної дії; `If-Match`/`version`.
- Повторна перевірка ущільнення для `CLIENT` під advisory-lock; для перенесення — з `exclude_appointment_id`.
- Що вже дає 1.2.4 (арх. 6.8): рушій приймає `excludeAppointmentId` (`AvailabilityQuery`), `StaffOccupancy` виключає запис; `CreateAppointment` уже вміє «будь-якого» (lock-и на кандидатів, цикл у `SAVEPOINT`), позиції запису з додатковими й комбо (`ServiceSpec::services`) і альтернативи. Лишається аудиторія `STAFF` (без ущільнення й мінімального часу, `outside_hours`), `RescheduleAppointment` (UPDATE того самого рядка, lock на стару й нову дату) і повторна перевірка перенесення з `exclude_appointment_id`. Вікна для форми майстра — `GET /api/v1/availability` (є з 1.2.4).
- API записів (арх. 7.4) з параметром `notify_client`. Сам outbox з'явиться на етапі 2, а поки параметр зберігається.
- Планувальник: `appointments:autocomplete` і push про `pending` понад 2 год (функції `appointments_to_autocomplete`, `pending_appointments_overdue`).
- Готово, коли:
  - недозволені переходи дають 422; дозволений виняток `cancelled` → попередній статус проходить лише через `RestoreAppointment` (actor `undo`, ≤ 24 год, незмінна `version`), а будь-який інший шлях із `cancelled` дає 422 (тест);
  - перенесення не конфліктує саме з собою;
  - автозавершення відбувається через 12 год після кінця;
  - кожна дія пише `action_log` з `before`/`after`.
- Стан (2026-12-07): **виконано локально** (локальний коміт у `main`; PR, рев'ю й CI на GitHub — після появи віддаленого репозиторію). Що зроблено й де лежить — арх. 7.19. Коротко:
  - API: `GET /appointments/{id}`, `POST /appointments` (`idempotent:staff_appointment`), `PATCH /appointments/{id}` (`if.match`: нотатка, фактична сума), `POST /appointments/{id}/{confirm|decline|cancel|complete|no-show|reschedule}` (`if.match:optional`); майстер студії — лише свої записи (чужий — 404, чужий `staff_id` — 403);
  - Actions `CreateStaffAppointment` (→ `CreateAppointment` з `STAFF`: будь-який час від 31 дня тому до 730 днів уперед, робочий час або явний `outside_hours`, EXCLUDE → 409 з альтернативами, `confirmed`), `ConfirmAppointment`, `DeclineAppointment`, `CancelAppointment` (причина), `CompleteAppointment` (`final_price_amount`), `MarkAppointmentNoShow`, `RescheduleAppointment` (UPDATE того самого рядка, lock-и на стару й нову дату; `STAFF` — з іншим майстром і послугами; `CLIENT` — повторна перевірка вікон з `exclude_appointment_id`), `UpdateAppointment`, `RestoreAppointment` (за рядком `action_log` скасування);
  - переходи — `AppointmentStatus::canBecome()`, недозволені — 422 `invalid_status_transition` (новий код); `appointment_events`, `action_log` з `before`/`after`, `calendar_version++` і подія `AppointmentChanged` у кожній дії; `notify_client` зберігається в історії й журналі;
  - `appointments:autocomplete` щогодини: функції `appointments_to_autocomplete()` і `pending_appointments_overdue()` → задачі `TenantJob` по тенанту; завершення через 12 год (`system`), одне нагадування про `pending` понад 2 год — подія `AppointmentPendingOverdue` (push — 1.4.6);
  - рішення понад план: одна подія `AppointmentChanged` з видом зміни замість шести; `If-Match` у діях необов'язковий; «виконано» й «не прийшов» — лише після початку запису; новий клієнт майстра без телефону — завжди новий запис клієнта;
  - тести: `AppointmentActionsTest` (уся матриця 6 статусів × 6 дій, журнали, PATCH, перенесення не конфліктує саме з собою), `AppointmentLifecycleTest` (`RestoreAppointment`, перенесення клієнтом за кейсами арх. 6.6, автозавершення й нагадування), `AppointmentRaceTest` (окремі процеси);
  - не зроблено в межах задачі: лічильники клієнта (`visits_count`, `no_show_count`, `last_visit_at`) дії не змінюють — у архітектурі не визначено, хто їх рахує (1.2.6 або 1.2.10); маршрути клієнта `/b/{code}` (1.3.3); outbox за `notify_client` (етап 2); push (1.4.6); `dryRun` для `PlanExecutor` (1.5.6).

**1.2.6 Клієнти** · BE · залежить від: 1.1.3 · ‖ 1.2.1–1.2.5
- `clients`, `client_aliases`, сідер `name_variants` (≈ 300 імен).
- Пошук: trigram + варіанти імен + останні цифри телефону.
- Чорний список: 422 `contact_master`, аудит через `pgsql_audit`. Для публічного запису це вже працює з 1.1.6 за `clients.blocked_at` (арх. 7.13, тест у `BookingTest`); сюди — блокування й розблокування з API майстра, `blocked_by` і решта каналів.
- Склейка й роз'єднання (`client_merges.snapshot`).
- Базова таблиця `channel_identities` (без каналів), `client:erase`.
- Від 1.2.5 (арх. 7.19): майстер створює клієнта прямо в записі (`Clients\Actions\FindOrCreateClientForStaff`: з телефоном — прив'язка до клієнта з тим самим номером, без телефону — завжди новий клієнт лише з іменем; `phone_source = staff`, `first_channel = staff_app`, `created_by_staff_id`), тож пошук і склейка мають враховувати клієнтів без телефону. Лічильники `visits_count`, `completed_visits_count`, `no_show_count`, `last_visit_at` дії записів поки не змінюють — визначити, хто й коли їх рахує (тут або в 1.2.10). Клієнта з чорного списку майстер записати може (арх. 8.5.3), блокування діє лише на клієнтські канали.
- Готово, коли:
  - «Лена» знаходить «Олену» й «Альону»;
  - запис від заблокованого клієнта не створюється, а аудит пережив відкат транзакції;
  - роз'єднання відновлює стан до склейки;
  - після `client:erase` ПД не лишається в жодній таблиці (тест).
- Стан (2026-12-07): **виконано локально** (локальний коміт у `main`; PR, рев'ю й CI на GitHub — після появи віддаленого репозиторію). Що зроблено й де лежить — арх. 7.20. Коротко:
  - схема: `clients.blocked_by` (майстер) і згенерована `search_name` з GIN `pg_trgm` (+ trigram за телефоном), `client_aliases`, `client_merges` (знімок для роз'єднання), базова `channel_identities`, глобальна `name_variants` і сідер `names:seed` (125 імен, 525 форм; `demo:seed` викликає його), функція `scrub_client_pii()`;
  - API: `GET/POST /clients` (сторінки; `?q=` — пошук), `GET/PATCH /clients/{id}` (`If-Match`), `POST /clients/{id}/block|unblock`, `GET /clients/{id}/history`, `POST /clients/merge`, `POST /client-merges/{id}/revert`;
  - пошук: кожне слово — початок слова імені з усіма формами з `name_variants` («Лена», «Лєна» → Олена, Альона), розмовна назва (`RememberClientAlias`), описки (`word_similarity ≥ 0,7`), цифри телефону від трьох;
  - чорний список — лише власник; публічний запис заблокованого — 422 `contact_master` з аудитом через `pgsql_audit`, що переживає відкат (тест через API);
  - склейка переносить записи, згоди, ідентичності й назви, заповнює порожні поля й переносить блокування; роз'єднання повертає стан до склейки (тест порівнює рядки й усі зв'язки);
  - `client:erase {tenant} {client}` стирає клієнта й склеєних з ним: записи, назви, ідентичності, згоди, знімки склейок, журнали (`scrub_client_pii`), збережені відповіді `Idempotency-Key`; тест шукає ПД у кожній таблиці схеми;
  - лічильники візитів вирішено вести тут: їх перераховує кожна зміна запису, склейка й роз'єднання (`ClientVisitStatsRefresher` у Booking → `RecordClientVisitStats`);
  - видимість у студії для клієнтів (скоуп `VisibleToActor`) зроблено вже тут, бо API клієнтів без неї відкривало б чужих клієнтів;
  - рішення понад план: `GET /clients/{id}`; пошук з `q` — одна сторінка найкращих збігів; `version` клієнта від лічильників не росте; склеєного клієнта напряму не стирають;
  - не зроблено в межах задачі: `POST /channel-identities/{id}/link|unlink` і решта полів `channel_identities` — 2.1.1 (до каналів ідентичностей не буває); ваги, фільтри й транслітерація `ClientMatcher` — 1.5.5; повідомлення й аудіо в `client:erase` — разом з їхніми таблицями (етап 2, 1.5.3).
- Після рев'ю віхи 1.2 (2026-12-07): журнал доступу Caddy писав пошук `?q=` (телефон чи ім'я) і курсор `?cursor=` списку клієнтів (base64 з іменем) — загальний критерій 7. Виправлено: `deploy/Caddyfile` замінює `q`, `cursor` і `authorization` на `REDACTED`, тест `AccessLogTest` запускає FrankenPHP з цим блоком журналу (арх. 14.5).

**1.2.7 HTTP-платформа** · BE · залежить від: 1.1.8 · ‖ 1.2.1–1.2.6
- Каталог кодів `problem+json` (арх. 7.11), middleware ідемпотентності для всіх потрібних маршрутів. Рендерер `problem+json` і базові коди вже є з 1.1.8 (арх. 7.12); middleware `idempotent:{scope}` (`Platform\Http\Middleware\EnsureIdempotency`) — з 1.1.6, лишається підключити його до маршрутів майстра й агента (арх. 7.8).
- Rate limits (арх. 7.10). `POST /auth/token` (10/15 хв на IP) зроблено в 1.1.8, публічні `GET` (60/хв на IP і тенант) і `POST` запису (5/10 хв на IP) — у 1.1.6 (`Platform\Http\RateLimits`); лишаються 3/год на телефон, 300/хв на токен та інші.
- Arch-тести модулів (`Contracts`/`Actions`/події).
- Дельта-синхронізації `GET /sync` і `sync_tombstones` у MVP немає (арх. 10.7, «На потім»).
- Готово, коли ліміти спрацьовують на заданих порогах.
- Стан (2026-12-07): **виконано локально** (локальний коміт у `main`; PR, рев'ю й CI на GitHub — після появи віддаленого репозиторію). Що зроблено й де лежить — арх. 7.14. Коротко:
  - каталог кодів: `ProblemRenderer::CODES` + `final`-підкласи `ApiProblem`, тест `ProblemCatalogTest` звіряє їх із заголовками `problems.php`; нові коди `version_mismatch` (412) і `precondition_required` (428, додано в арх. 7.11);
  - `if.match` (`RequireIfMatch`) і доменний `Platform\Support\VersionConflict` для PATCH (арх. 7.1); перший користувач — `PATCH /tenant` (1.2.12);
  - `idempotent` в API майстра (відбиток прив'язано до членства актора); `RouteConventionsTest` вимагає `idempotent` на маршрутах арх. 7.8, щойно вони з'являться (1.2.5, 1.5, етап 2), і `if.match` на кожному `PATCH /api/v1/*`;
  - ліміти: 300/хв на токен (усі маршрути з токеном), 3/год на телефон для запису (лише створені записи); зареєстровано й перевірено на порогах `public-manage` (30/хв, підключає 1.3.3), `auth-otp` і `agent-turns` (1.5). `POST /tg/session` — етап 2;
  - arch-тести модулів: межі (лише `Contracts`/`Actions`/`Events` і їхні типи), контракти — інтерфейси, Actions — `final` з `handle()` без HTTP, події — `final readonly` після коміту без моделей, queued listeners заборонено (рішення замість «queued listeners — `TenantJob`», арх. 3.2, 5.4).

**1.2.8 Повні тести ізоляції** · BE · залежить від: 1.2.1–1.2.6 (оновлюється з кожною новою таблицею)
- Від 1.2.6 (арх. 7.20): тенантні `client_aliases`, `client_merges`, `channel_identities` і функція `scrub_client_pii()` уже в `RlsCatalogTest`, глобальна `name_variants` — в allowlist; змішані запити двох тенантів у e2e варто доповнити `GET /clients?q=`.
- Арх. 5.7 п. 1–7.
- Джоб `octane-isolation-e2e`: FrankenPHP з `--workers=1`, перемішані запити двох тенантів.
- Готово, коли всі пункти зелені в CI і будь-яка нова таблиця без RLS валить збірку.
- Стан (2026-12-07): **виконано локально** (локальний коміт у `main`; PR, рев'ю й CI на GitHub — після появи віддаленого репозиторію; усі джоби, зокрема новий `octane-isolation-e2e`, прогнано локально тими самими командами). Що зроблено й де лежить — арх. 5.7 («Доповнення задачі 1.2.8»), 14.6. Коротко:
  - фікстура `Tests\Support\Isolation\TenantFixture` — повна студія, де кожна тенантна таблиця має рядки (частину створюють справжні запити API); перелік таблиць і маршрутів береться з каталогу БД і роутера, тож нова таблиця без рядків у фікстурі чи новий маршрут без запиту в матриці валить збірку (так само, як таблиця без RLS — `RlsCatalogTest`);
  - п. 2–3 на кожній тенантній таблиці (`TenantTablesIsolationTest`): без контексту — нічого не видно й нічого не пишеться; у контексті A — рівно рядки A, рядки B не читаються, не змінюються, не видаляються ні за `tenant_id`, ні за `id`, рядок B не вставляється, свій рядок не переноситься в B; знімок B до й після однаковий; `scrub_client_pii()` — лише в межах тенанта;
  - п. 3 через API (`ApiIsolationTest` + матриця `IsolationProbes`): кожен маршрут застосунку (59) з id іншого тенанта в шляху, фільтрах, тілі й пошуку (зокрема `GET /clients?q=` іменем, розмовною назвою й цифрами телефону іншого тенанта) — 404/422/403 і жодної позначки іншого тенанта у відповіді, знімок іншого тенанта не змінився;
  - п. 5 на справжніх задачах (`AutocompleteTenantAppointments`, `FlagTenantOverduePending`), п. 6 на всій схемі (`TRUNCATE`, `REFERENCES`, `TRIGGER`, власник, `CREATE` у схемі);
  - п. 7: CI-джоб `octane-isolation-e2e` — FrankenPHP з `--workers=1` з образу `ci` (`deploy/compose.ci.yaml`, profile `isolation`) і набір Pest `OctaneIsolation`: дві студії, 384 перемішані запити обох тенантів поперемінно, зокрема винятки посеред транзакції; жодних чужих позначок у відповідях, жодної транзакції, що лишилася відкритою;
  - рішення понад план: невідомий `staff` у `GET /stats/summary` — 422 замість нулів (відповідь не повторює чужий id, арх. 7.22); E2E потребує інтернету (Turnstile з тестовими ключами), як і `e2e-public`;
  - не зроблено: розмови й канали (етап 2) — їхні таблиці й маршрути додаються у фікстуру й матрицю разом з ними.

**1.2.9 Студія і видимість** · BE · залежить від: 1.1.3 · ‖ 1.2.1–1.2.6
- Режим `solo`/`studio`, `tenant:staff:add`, `tenant:suspend|resume`.
- Policies і скоуп `VisibleToActor` (арх. 5.6), обмеження `master_ref`. Замінюють спрощене правило v0 з 1.1.8 (`Identity\Contracts\MemberDirectory`, `Member::canSeeStaff()`, арх. 7.12).
- `GET /me` з `tenant.mode`, `role`, `staff[]` — уже є з 1.1.8; лишається перевірка `tenants.status = suspended` при вході й у `tenant.token`.
- Від 1.2.4 (арх. 6.8): зміна `is_active`/`is_bookable` майстра й `tenant:staff:add` мають збільшувати `calendar_version` у своїй транзакції — інакше кеш доступності показуватиме старий склад кандидатів «будь-якого» до 5 хв. Видимість у `GET /api/v1/availability` поки за правилом v0 (`Member::canSeeStaff()`).
- Готово, коли майстер студії не бачить чужих записів, клієнтів без записів до нього і розмов цих клієнтів, а власник бачить усе.
- Стан (2026-12-07): **виконано локально** (локальний коміт у `main`; PR, рев'ю й CI на GitHub — після появи віддаленого репозиторію). Що зроблено й де лежить — арх. 7.21. Коротко:
  - Policies модулів (`Booking`, `Scheduling`, `Catalog`, `Tenants`, `Clients` — `<Модуль>/Policies`, методи на `Member`) і скоупи `VisibleToActor` (записи, клієнти) замінили правило v0 в усіх контролерах; `Member::staffScope()` і `Member::staffFor()` (обмеження `master_ref`: майстер студії завжди діє за себе);
  - `GET /staff` (власнику — усі, майстру — він сам) і `PATCH /staff/{id}` (`If-Match`, лише власник): ім'я, опис, колір, порядок, онлайн-запис, активність; `calendar_version++` для `is_active`, `is_bookable`, `position`; purge сторінок; неактивний майстер не входить у застосунок, себе й останнього активного вимкнути не можна;
  - `tenant:staff:add` (під `nails_app`, соло стає студією, `calendar_version++`), `tenant:suspend|resume` (`pgsql_ops`, purge); вхід і `tenant.token`/`tenant.manual` призупиненого тенанта — 403 `tenant_suspended` (новий код), вхід переходить на інший тенант користувача;
  - критерій покриває `StudioVisibilityTest`: записи (список, фільтр, картка, PATCH, дії, перенесення, запис до чужого майстра, календар, «будь-який») і клієнти (список, пошук, картка, історія); власник бачить усе;
  - не зроблено в межах задачі: розмови — їх ще немає (етап 2; правило — той самий скоуп клієнтів), топіки Mercure (1.2.11), `master_ref` в інструментах агента (1.5), видалення майстра з API (лише `is_active`).

**1.2.10 Статистика** · BE · залежить від: 1.2.5
- Від 1.2.6 (арх. 7.20): лічильники клієнта (`visits_count`, `completed_visits_count`, `no_show_count`, `last_visit_at`) уже ведуться — їх перераховує кожна зміна запису; «нові й повторні клієнти» можна рахувати з записів або з них.
- `GET /stats/summary` (арх. 7.4).
- Від 1.2.5 (арх. 7.19): `final_price_amount` заповнюється при «виконано» (передана сума або сума запису) і при автозавершенні (сума запису); скасування — `cancelled_by` (актор) і `cancel_reason`; переходи й моменти — в `appointment_events`.
- Готово, коли тест на фікстурі дає очікувані суми виручки (за `final_price_amount` виконаних записів), скасувань за актором, джерел і нових та повторних клієнтів.
- Стан (2026-12-07): **виконано локально** (локальний коміт у `main`; PR, рев'ю й CI на GitHub — після появи віддаленого репозиторію). Що зроблено й де лежить — арх. 7.22. Коротко:
  - `GET /stats/summary?from&to&staff` (період до 366 днів у поясі тенанта): записи за статусами, скасування (`by_client`, `by_staff`, `by_other` і докладно `by_actor`), неявки, виручка за `final_price_amount` виконаних, середній чек, топ-5 послуг виконаних записів, джерела (`source` + `referral_src`), нові й повторні клієнти;
  - модуль `Reporting` (контракт `Statistics` для `get_stats` агента, `StatsPolicy`: власник — студія або будь-який майстер, зокрема вимкнений, майстер студії — лише своя статистика, чужий `staff` — 403, невідомий — 422); агрегати — `Booking\Contracts\AppointmentStatistics` (власних таблиць у Reporting немає);
  - рішення понад план: усі показники прив'язано до часу візиту в періоді; «новий клієнт» рахується з записів (без візиту до початку періоду; у статистиці майстра — до цього майстра), а не з лічильників клієнта — лічильники поточні й на всю студію;
  - тест `StatsSummaryTest`: фікстура студії за грудень з очікуваними виручкою, скасуваннями за актором, джерелами, новими й повторними клієнтами (для студії й кожного майстра), межі періоду в поясі тенанта, справжні дії API.

**1.2.11 Realtime: серверна частина** · BE · залежить від: 1.1.S1, 1.1.8 · ‖ 1.2.1–1.2.10
- Стан (2026-12-07): **виконано локально, крім події на staging** (локальний коміт у `main`; PR, рев'ю й CI на GitHub — після появи віддаленого репозиторію). Що зроблено й де лежить — арх. 7.7. Коротко:
  - `App\Platform\Realtime`: `MercureTokens` (JWT RFC 9068, `web-token/jwt-library` 4.3.1), `RealtimeTopics`, `RealtimePublisher` → `MercurePublisher` (HTTP POST на `MERCURE_URL` з JWT видавця) або `NullRealtimePublisher` (без конфігурації), задача `PublishRealtimeUpdate` (`#[SystemJob]`, черга `notifications`), `CalendarChanged`, `MercureHub` (директиви хаба для Octane з `config/realtime.php`);
  - `POST /api/v1/realtime/token` (`Identity\Actions\IssueRealtimeToken`): 1 год, свій топік `…/u/{user}` і майстри за `Member::staffScope()` — власнику URL Pattern `…/s/:staff`, майстру — свій `…/s/{staff}`; у відповіді — готовий `subscribe_url`; вимкнений майстер і призупинений тенант токена не отримують (`tenant.token`);
  - `calendar.changed {from, to}` після коміту: `AppointmentChanged` (будь-який тип; обидва майстри й крайні дати перенесення) і `ScheduleChanged` (шаблон — `to: null`), одна публікація з топіками всіх зачеплених майстрів;
  - тест ізоляції топіків (арх. 5.7 п. 8) — на справжньому хабі FrankenPHP у CI-джобі `tests` (`MercureIsolationTest`); подію з Horizon до тестового SSE-клієнта доведено на dev-стеку (curl і OkHttp 5.5.1);
  - рішення понад план: публікація лише з черги через HTTP, без `mercure_publish()` з Octane; без історії (`transport local`); `write_timeout 0s`; `sleep: 1` у supervisor `fast` (Horizon); `calendar.changed` не йде за зміни правил, послуг і складу майстрів;
  - **не виконано:** подія з Horizon до SSE-клієнта на **staging** (staging ще немає, 1.1.10); видача cookie з токеном для веб-адмінки — етап 3 (хаб cookie приймає, перевірено). Перевірку на staging явно перенесено в «Готово, коли» задачі 1.1.10; до неї задача прийнята умовно. Рев'ю віхи 1.2 підтвердило на чистому локальному стеку: подія доходить за 0,1–0,4 с, ізоляція тенантів і майстрів працює.
- `RealtimePublisher` (HTTP POST на хаб із JWT видавця, арх. 7.7) або запасний варіант, обраний спайком.
- `POST /api/v1/realtime/token` (JWT підписника на 1 год лише з дозволеними топіками), топіки `…/u/{user}` і `…/s/{staff}`, видимість у студії (арх. 5.6).
- Публікація `calendar.changed` після коміту змін записів і розкладу.
- Від 1.2.5 (арх. 7.19): кожна зміна запису після коміту дає `Booking\Events\AppointmentChanged {tenantId, appointmentId, type, actor, staffIds, dates}` — для перенесення обидва майстри й обидві дати; синхронний слухач ставить задачу публікації в топіки `…/s/{staff}` з `from`/`to` = крайні `dates`.
- Готово, коли тест ізоляції топіків (арх. 5.7 п. 8) зелений, а подія з Horizon доходить до тестового SSE-клієнта на staging.
- Від 1.2.9 (арх. 7.21): дозволені топіки — за `Member::staffScope()` (власник — усі майстри, майстер — свій); вимкнений майстер і призупинений тенант токена не отримують (`tenant.token`).

**1.2.12 Профіль тенанта, контакти й посилання «Поділитись» (API)** · BE · залежить від: 1.1.3, 1.2.7 · ‖ 1.2.1–1.2.11
- `GET/PATCH /api/v1/tenant` (арх. 7.4): назва, режим, `city`, `address`, `address_precision`, `lat`/`lng`, `contacts` (`phone_public`, `instagram_username`, `viber_url`) з валідацією арх. 7.4. `show_in_catalog` API не віддає й не змінює. Подія `TenantProfileChanged` → purge сторінок тенанта.
- `GET /api/v1/tenant/share`: `booking_url` (`src=link`), `qr_url` (`src=qr`), `instagram_bio_url` (`src=ig`), `landing_url`, `qr_caption`, `telegram` (до етапу 2 завжди `null`; джерело — `channel_accounts`, з'являється в 2.3.2), `instagram`, `viber` з `tenants.contacts` (арх. 7.4, таблиця джерел). Базовий URL — з `PUBLIC_BASE_URL` (зараз `https://example.ua`).
- Відповідь `contact_master` (чорний список, 1.2.6) бере публічні контакти з того самого профілю.
- Готово, коли:
  - тести валідації контактів зелені: Instagram з посиланням і без, Viber-посилання й номер телефону → `viber://chat?number=…`, неправильні значення дають 422;
  - `GET /tenant/share` повертає `null` для незаповнених контактів і для Telegram, а мітки `src` у посиланнях збігаються з тими, що пише `referral_src` (тест);
  - токен тенанта A не читає й не змінює профіль B;
  - майстер студії (не власник) отримує 403 на `PATCH /tenant`, а `GET /tenant/share` йому доступний.
- Стан (2026-12-07): **виконано локально** (локальний коміт у `main`; PR, рев'ю й CI на GitHub — після появи віддаленого репозиторію). Що зроблено й де лежить — арх. 7.15. Коротко:
  - `GET/PATCH /tenant` і `GET /tenant/share` (`Tenants\Http\Controllers\TenantController`); PATCH — з `If-Match` (412/428 з 1.2.7), лише власник; контакти зливаються за ключами;
  - контакти розбирають `Tenants\Support\InstagramUsername`, `ViberLink` і `PhoneNumber::normalizeUa()` (публічний телефон може бути й стаціонарним);
  - зміна пише `action_log` (`tenant.profile_update`) і подію `TenantProfileChanged` після коміту. Синхронний слухач ставить у чергу `Platform\EdgeCache\PurgeEdgeCache`: Cloudflare API за `CLOUDFLARE_ZONE_ID`/`CLOUDFLARE_API_TOKEN` (дає замовник, Z2), без них — лише запис у журнал;
  - `contact_master` бере контакти з того самого профілю (тест через `PATCH /tenant`);
  - не зроблено в межах задачі: Telegram у «Поділитись» (2.3.2), лендінг `/{slug}` (1.3.1 — зроблено 2026-12-06, `landing_url` відкриває лендінг), перевірка deep link Viber на пристрої (арх. 19).

### Віха 1.3 — Публічні сторінки

**Мета віхи:** готовий лендінг майстра і повна сторінка запису. Сторінки швидкі на мобільних, кешуються на edge і захищені від ботів.

**1.3.1 Лендінг** · WEB/BE · залежить від: 1.2.1, 1.2.12
- Blade `/{slug}` з фіксованими блоками (арх. 11.7). Адреса й контакти беруться з профілю тенанта (1.2.12), `tenant_landing.contacts` керує лише показом і порядком.
- `tenant_landing` з `draft` і `published`; API лендінгу й портфоліо; `PUT /portfolio/order`.
- Обробка фото в черзі `media`: WebP 320/640/1080/1600, вирізання EXIF/GPS, OG-зображення 1200×630.
- Акцентні токени з перевіркою контрасту; JSON-LD `NailSalon`.
- `/sitemap.xml` (`published_tenant_slugs()`), `tenant_slug_history` + 301, `address_precision`, `indexable`. `tenant_id_by_slug()` з 1.1.6 уже повертає `is_current` (поки завжди `true`): з історією функція змінюється `create or replace` з тим самим типом результату, а `TenantSlugResolver` — щоб віддавати старий slug для 301.
- Готово, коли:
  - на лендінгу немає JS, крім лайтбоксу;
  - у завантажених варіантах фото немає EXIF (тест);
  - зміна slug дає 301 зі старого.
- Стан (2026-12-06): **виконано локально** (локальний коміт у `main`; PR, рев'ю й CI на GitHub — після появи віддаленого репозиторію). Що зроблено й де лежить — арх. 7.23. Коротко:
  - API: `GET/PUT /tenant/landing`, `POST /tenant/landing/publish`, `POST|DELETE /tenant/landing/photos/{hero|avatar}`, `GET|POST /portfolio`, `PATCH|DELETE /portfolio/{id}`, `PUT /portfolio/order`; slug змінюється в `PATCH /tenant` (лише власник; зайнятий чи зарезервований — 422);
  - обробка фото — `Tenants\Jobs\ProcessLandingImage` у черзі `media` → `Platform\Media\ImageProcessor` (Intervention Image 4.4.3 + GD): WebP 320/640/1080/1600 з поворотом за EXIF, без EXIF/GPS (тест), OG 1200×630 для обкладинки; HEIC не приймається, AVIF не генерується;
  - `/{slug}` (Blade, JS лише лайтбокс — тест), акцент (8 пресетів або HEX з перевіркою контрасту) і на `/{slug}/book`, JSON-LD `NailSalon`, `address_precision`, `indexable`, `/sitemap.xml`, `tenant_slug_history` + 301 (зі збереженням query) і старий slug як синонім у публічному API;
  - purge: `LandingPublished` (лендінг, запис, Mini App, карта сайту), `LandingChanged` (портфоліо), `TenantSlugChanged` (старі адреси) — уже підключено, 1.3.4 лишається лише purge після деплою;
  - відхилення від арх. (оновлено там само): `tenant_slug_history` — тенантна з RLS; фото в JSON — опис `{image_id, status, …}`, а не `*_path`; ім'я файлу — випадковий токен, а не хеш; `intervention/image-laravel` не потрібен; портфоліо без чернетки; до першої публікації `/{slug}` — типовий вигляд з `noindex`, а не 404;
  - не зроблено в межах задачі: CSP-nonce для inline-стилю акценту, скрипта лайтбоксу й JSON-LD (1.3.4); `robots.txt` (з доменом, 1.3.4); перевірка OG-превʼю в месенджерах і Rich Results (потрібен домен); екран «Лендінг» в Android (1.4.x).

**1.3.2 Сторінка запису — повна** · WEB · залежить від: 1.1.7, 1.2.4, 1.2.5
- Додаткові послуги чипами, комбо з діапазоном часу, вибір майстра в студії, «будь-який вільний». Ціна й тривалість на картці послуги — з урахуванням перевизначень майстрів (`staff_services`, 1.2.1): у студії з різними цінами — «від …» (арх. 6.4); зараз bootstrap віддає ціну послуги, а ціну майстра показують лише `slots` і сам запис (арх. 7.16).
- Календар із `/availability/days`; динамічна легенда.
- Turnstile (managed, `interaction-only`, `action: booking`, оновлення токена).
- Обробка 409/422/429 зі збереженням введених контактів; «Готово» з `.ics`.
- Шар `Platform` з реалізацією `WebPlatform`; інтерфейс `TelegramPlatform` поки заготовка.
- Список кодів операторів із конфігурації сервера; unit-тест, що libphonenumber вважає кожен код мобільним.
- Готово, коли Playwright покриває соло й студію, комбо, додаткові послуги, 409 з альтернативами і клієнта з чорного списку.
- Що вже дає 1.2.4 (арх. 6.8, 7.13): `availability/days|slots` приймають `addons[]` і «будь-якого» (без `staff`); у `slots` — `addon_ids`, `staff_id: null`, найменші `duration_min`/`price_amount`, `price_is_from` і `end` кожного вікна за тривалістю призначеного майстра; `POST bookings` приймає `addon_ids` і `staff_id: null`, у відповіді — `staff` (призначений) і `addons`; помилки вибору — 422 `addons`/`addon_ids`, `staff`/`staff_id`. Чи діє «будь-який вільний», острівець дізнається з 422 «Оберіть майстра» (у bootstrap прапорця ще немає — додати разом з UI). Вікна вже ущільнені сервером. З 2026-12-06 (виправлення після перевірки на пристрої, арх. 7.11, 7.13): вільний час, якого немає серед вікон клієнта (ущільнення, мінімальний час, горизонт, сітка, графік), — 409 `slot_not_offered` з альтернативами, а `slot_taken` — лише коли час перетинає інший запис; острівець показує для нього окремий текст. З 1.3.1 сторінка запису бере акцент опублікованого лендінгу.
- Що вже дає 1.1.7 (арх. 11.9): віджет Turnstile (`interaction-only`, `action: booking`, скидання після кожної відповіді сервера, відправка після появи токена), обробка 409 з альтернативами, `contact_master`, 422 Turnstile і застарілої згоди, 429, 503 і обриву зв'язку (той самий `Idempotency-Key`) зі збереженням контактів; простий вибір майстра, коли їх кілька (без «будь-якого вільного»); список кодів операторів у `config/booking.php` з unit-тестом libphonenumber; Playwright-інфраструктура (`playwright.config.ts`, `tests/e2e`, CI-джоб `e2e-public` з підміною `POST /bookings` і скрипта Turnstile через `page.route`). Лишається: додаткові послуги, комбо, «будь-який вільний», динамічна легенда, `.ics`, шар `Platform`, Playwright для студії й чорного списку на справжніх даних.
- Стан (2026-12-06): **виконано локально** (локальний коміт у `main`; PR, рев'ю й CI на GitHub — після появи віддаленого репозиторію; джоби CI прогнано локально тими самими командами). Що зроблено й де лежить — арх. 11.10. Коротко:
  - bootstrap: `kind` і `addon_ids` послуг, `addons`, ціни й тривалість кожного майстра (`staff[].offers`, для комбо — сума складових), `rules.any_staff`; на сторінці лише те, що хтось виконує (`BookingPageQuery`, нові методи `ServiceDirectory`);
  - острівець: чипи додаткових, комбо з бейджем знижки, діапазоном часу й поясненням, рядок майстрів студії з «Будь-який вільний» і цінами, «від …» за перевизначеннями, динамічна легенда з `/availability/days`, «Готово» з `.ics`; логіка вибору й цін — `catalog.ts` з unit-тестами; JS 26,2 КБ gzip;
  - шар `Platform`: `WebPlatform` (кнопки сторінки, «Назад» через історію, Blob для `.ics`) і заготовка `TelegramPlatform`;
  - `demo:seed --studio` — демо-студія `demo-studio` для E2E (dev і CI); Playwright: соло (справжній запис з `.ics`, справжній 409 з альтернативами сервера), студія («будь-який» і ціни майстрів, справжній запис комбо з додатковою для «будь-якого», справжній клієнт із чорного списку) і старі сценарії з підміненим `POST`;
  - рішення понад план і відхилення від арх. (оновлено там само): `.ics` для вебу складає острівець, маршрут `GET /b/{code}.ics` лишається для Mini App; «будь-який вільний» — за загальними правилами; `price_is_from` у `slots` враховує й додаткові; ліміт 5/10 хв на IP можна підняти змінною `PUBLIC_BOOKINGS_PER_WINDOW` лише для стендів E2E;
  - не зроблено в межах задачі: кнопка Telegram на «Готово» (етап 2), `TelegramPlatform` (2.4.2), відкриття `.ics` на справжніх Android та iOS не перевірено (арх. 19).

**1.3.3 Керування записом за посиланням** · BE/WEB · залежить від: 1.2.5
- 12-символьний base62-код у `manage_code_hash`, `appointment_by_manage_code()`, строк дії. Генерацію коду, хеш і строк (кінець візиту + 7 днів) при записі робить 1.1.6 (`Booking\Support\ManageCode`, арх. 7.13); сюди — функція пошуку, сторінка й дії.
- Сторінка `/b/{code}`: деталі, «Скасувати» (завжди), «Перенести» (крок 1 з тими самими правилами; запис у `pending` знову чекає підтвердження).
- `noindex`, `Referrer-Policy: no-referrer`, rate limit 30/хв.
- Код у журналах не зберігається: журнал доступу Caddy пише URI, тож шлях `/b/{code}` (і `/b/{code}/slots`) маскується в `deploy/Caddyfile`. Поле `request>uri` приймає лише один фільтр, тому фільтр `query` (`q`, `cursor`, `authorization`, 1.2.6 після рев'ю) замінюється на `multi_regexp` з тими самими параметрами; `tests/Unit/Security/AccessLogTest.php` доповнюється шляхом `/b/…` (арх. 14.5).
- `GET /b/{code}/slots` і повторна перевірка перенесення — з `exclude_appointment_id` = цей запис (арх. 6.2). Рушій і `StaffOccupancy` приймають його з 1.2.4 (`AvailabilityQuery::excludeAppointmentId`, арх. 6.8); обидва кейси перенесення 6.6 зелені на рівні рушія (`FullAvailabilityEngineTest`).
- Від 1.2.5 (арх. 7.19): `RescheduleAppointment` з `AppointmentReschedule(start, Audience::Client)` уже перевіряє новий час серед вікон клієнта з `exclude_appointment_id` (409 з альтернативами без власного запису) і ставить статус за режимом підтвердження нової дати, а `manage_code_expires_at` зсуває разом із кінцем візиту; `CancelAppointment` приймає актора клієнта (`AppointmentActor(ActorKind::ClientWeb, client_id)`) і причину `client_cancelled`. Обидва кейси перенесення 6.6 зелені на рівні Action (`AppointmentLifecycleTest`). Лишаються функція пошуку за кодом, сторінка, маршрути й ліміт.
- Від 1.3.2 (арх. 11.10): «Перенести» може перевикористати крок «Вибір» острівця (`PickStep`, `catalog.ts`, `legend.ts`) з попередньо вибраною послугою й додатковими запису; середовище — лише через шар `Platform` (`resources/js/booking/platform`). Демо-студія `demo-studio` (`demo:seed --studio`) і `tests/e2e/helpers.ts` годяться для Playwright керування записом. `.ics` на «Готово» веб-сторінка складає сама, тож `GET /b/{code}.ics` потрібен лише Mini App (2.4.2) — його можна зробити тут разом із пошуком за кодом.
- Готово, коли прострочений код дає 404, скасування звільняє слот, перебір кодів упирається в ліміт, а перенесення показує вікна без власного запису (кейси арх. 6.6: «свій 12:00 + чужий 09:00 → 10:00, 11:00, 12:00», «лише свій 12:00 → 09:00, 10:00, 11:00»).
- Стан (2026-12-06): **виконано локально** (локальний коміт у `main`; PR, рев'ю й CI на GitHub — після появи віддаленого репозиторію; джоби CI прогнано локально тими самими командами). Що зроблено й де лежить — арх. 11.11. Коротко:
  - `appointment_by_manage_code(p_code_hash, p_now)` (лише хеш, не прострочений код, активний тенант), контракт ядра `ManageCodeResolver` і middleware `tenant.manage_code` — після `throttle:public-manage` (30/хв з IP, спільний для сторінки й API), тож перебір рахується до БД; `secret.url` — no-store, `Referrer-Policy: no-referrer`, noindex на будь-якій відповіді;
  - API `/api/public/v1/b/{code}`: запис (без імені й телефону клієнта), `days` і `slots` без власного запису (через кеш доступності), `cancel` і `reschedule` — ті самі Actions від актора `client_web`; клієнт змінює лише запис, що ще не почався (422);
  - сторінка `/b/{code}` з острівцем `manage.tsx`: деталі, «Змінити час» (календар і вікна з тими самими правилами), «Додати в календар», «Скасувати запис» з підтвердженням, контакти, «Записатися знову»; JS — 24,0 КБ gzip, сторінки запису — 27,5 КБ (спільний чанк);
  - код у шляху маскують журнал доступу Caddy (`multi_regexp` разом із `q`, `cursor`, `authorization`; і в `Referer`) і `SecretRedactor`;
  - тести: Pest (API, сторінка, журнали, матриця ізоляції), Vitest, Playwright `manage.spec.ts`;
  - відхилення від арх. (оновлено там само): `GET /b/{code}/days` додано для календаря; функція пошуку приймає «зараз» параметром; ліміт для стендів E2E — `PUBLIC_MANAGE_PER_MINUTE`; чипів причини скасування немає; «Перенести» змінює лише час;
  - не зроблено в межах задачі: `GET /b/{code}.ics` для Mini App (2.4.2), push майстру про дії клієнта (1.4.6).

**1.3.4 Cloudflare і заголовки** · OPS/BE · залежить від: 1.1.10, домен (Z1)
- Cache Rules (арх. 14.1); задача purge за подіями `LandingPublished`, `ServicesChanged`, `BookingRulesChanged`, `ScheduleChanged` і після деплою шаблонів. `TenantProfileChanged` (1.2.12), `ServicesChanged` (1.2.1) і `BookingRulesChanged` (1.2.3) уже підключено (`Tenants\Listeners\PurgeTenantPages`, арх. 7.15, 7.16, 7.18); `ScheduleChanged` purge не потребує — розкладу в кешованому HTML немає (рішення 1.2.2, арх. 11.3).
- WAF-виняток для `/webhooks/*`, правило rate limiting для `POST /api/public/*` і `/api/v1/auth/*`.
- Від 1.3.1 (арх. 7.23): purge після `LandingPublished`, `LandingChanged` і `TenantSlugChanged` уже підключено (`PurgeTenantPages`), лишається purge після деплою шаблонів. CSP має дозволити inline-код публічних сторінок через nonce: `<style>` акценту (лендінг і запис), `<script>` лайтбоксу й `<script type="application/ld+json">` на `/{slug}`. `robots.txt` з `Sitemap: https://<домен>/sitemap.xml` — разом із доменом. Cache Rule для `/media/*` — immutable (імена файлів незмінні).
- Від 1.3.2 (арх. 11.10): нових inline-фрагментів сторінка запису не отримала; `.ics` острівець віддає завантаженням з `blob:`-адреси (`URL.createObjectURL`) — після ввімкнення CSP перевірити «Додати в календар» (є в `booking.spec.ts`).
- Віджет Turnstile на домені; CSP з nonce (`spatie/laravel-csp` 3.32.0); `frame-ancestors 'none'` на всіх публічних сторінках (виняток для `/{slug}/tg` додає 2.4.2, арх. 11.8).
- Публічні маршрути без cookies і сесій. Що вже дає 1.1.7 (арх. 11.9): група middleware `public` без сесії, cookies і CSRF (тест перевіряє відсутність `Set-Cookie` на `/{slug}/book`), `Cache-Control: public, s-maxage=3600` на сторінці запису (без кешу для 404), `Cache-Control: public, max-age=31536000, immutable` для `/build/assets/*` у Caddy.
- Готово, коли:
  - повторний запит лендінгу віддається з кешу (`cf-cache-status: HIT`);
  - публікація змін інвалідовує кеш;
  - `/api/public/*` має `no-store`;
  - у відповідях публічних сторінок немає `Set-Cookie`.
- Стан (2026-12-06): **частково, відкладено до домену (Z1)**. Задачу свідомо відкладено до появи домену й зони Cloudflare; зроблено лише те, що перевіряється локально (локальний коміт у `main`, арх. 11.12):
  - CSP на лендінгу, сторінці запису й сторінці керування записом — **хешами** inline-коду (стиль акценту, скрипт лайтбоксу) замість nonce, бо HTML кешується на edge; без `unsafe-inline`/`unsafe-eval` (zod — `jitless`), Turnstile дозволено, `frame-ancestors 'none'`; власний middleware замість `spatie/laravel-csp` (оновлено арх. 2.1, 11.2, 15.4);
  - `GET /robots.txt` з `Sitemap:` на `PUBLIC_BASE_URL`;
  - перевірено: Pest (`SecurityHeadersTest`: хеші, `frame-ancestors`, без `Set-Cookie` на всіх публічних сторінках; `no-store` на `/api/public/*` — `CacheHeadersTest`), Playwright `security.spec.ts` (жодного порушення CSP зі справжнім Turnstile, лайтбоксом і `.ics`);
  - **відкладено (потрібні домен і доступ до зони):** Cache Rules і `cf-cache-status: HIT`, перевірка purge на справжній зоні, purge після деплою шаблонів (разом із `deploy/deploy.sh`, якого ще немає), WAF-виняток для `/webhooks/*`, правило rate limiting Cloudflare, Turnstile на домені, розмежування маршрутів за хостом. Точні правила для налаштування — арх. 14.1.

**1.3.5 Якість публічних сторінок** · QA/WEB · залежить від: 1.3.1–1.3.4
- Вимір LCP на середньому Android у 4G (ціль < 2 с), контроль бюджету JS ≤ 30 КБ gzip уже як помилка CI.
- Що вже дає 1.1.7: `scripts/island-size.mjs` (`npm run size`) рахує JS острівця після збірки; щоб бюджет став помилкою CI, у джобі `quality` достатньо `npm run size -- --strict`. Після 1.3.2 острівець — 26,2 КБ gzip (запас ≈ 3,8 КБ).
- Базова доступність форм: мітки, фокус, контраст.
- Готово, коли цілі досягнуто або відхилення задокументовано з планом виправлення.
- Стан (2026-12-06): **виконано локально з задокументованим відхиленням** (локальний коміт у `main`; арх. 11.13):
  - бюджет JS — помилка CI: `npm run size -- --strict` у `quality` для кожного острівця (запис — 27,6 КБ gzip, керування записом — 24,0 КБ);
  - LCP — скрипт `npm run lcp` (емуляція: Pixel 7, 150 мс, 1,6 Мбіт/с, CPU ×4, медіана 5 холодних завантажень): лендінг 0,46 с (з обкладинкою, схожою на фото, 112 КБ — 1,0 с), запис 0,58–0,60 с, керування записом 0,57 с — ціль < 2 с досягнуто в емуляції;
  - відхилення: справжнього Android, домену й Cloudflare немає — вимір на телефоні відкладено до пілоту; ризик — обкладинка 1600 на телефонах з DPR ≥ 2,63 (150–470 КБ для справжнього фото); план — вимір на пристрої, за потреби варіант 1280 і/або нижча якість для 1600;
  - доступність — Playwright з `@axe-core/playwright` 4.14.1 (WCAG 2.1 A/AA) на лендінгу, «Вибір», «Контакти» (з помилками), керуванні записом і «Змінити час», плюс видимий фокус з клавіатури; виправлено назву посилань послуг на лендінгу (WCAG 2.5.3). TalkBack і шрифт 200 % не перевірено.
  - Виправлення після приймання віх 1.3–1.5.1 (2026-12-07, сервер, арх. 7.12, 11.12): `<meta name="description">` на `/{slug}/book` (Lighthouse SEO був 91; `BookingPageTest`); українські сторінки помилок замість англійських стандартних Laravel — невідомий slug, призупинений тенант, недійсне посилання `/b/{code}`, 429, 500 (`ErrorPagesTest`, axe у `accessibility.spec.ts`); справжні відповіді API звіряються з `openapi.json` (`OpenApiConformanceTest` у джобі `tests`), і контракт виправлено: цілі `cancellations.by_client|by_staff` замість `const: 0`, булеві `blocks`, елементи довідника, розширення problem, 422 роз'єднання склейки.

### Віха 1.4 — Android без агента

**Мета віхи:** застосунок повністю закриває ручне керування: розклад, записи, клієнти, послуги, правила, лендінг і профіль, «Поділитись» (1.4.10), статистика, push і realtime. Екрани — зі стандартних компонентів Material 3 з темою в `:core:designsystem` (арх. 1.5).

**1.4.1 Архітектура застосунку** · AND · залежить від: 1.1.9, 1.2.7
- Усі модулі (арх. 10.2); онлайн-репозиторії; Room 3 лише як кеш останніх відповідей «Сьогодні» і «Тиждень».
- `RefreshCoordinator`: перезапит відкритого екрана при виході на передній план, події Mercure, FCM `refresh` і pull-to-refresh (арх. 10.7); банер «Офлайн», режим лише читання.
- Мапінг `problem+json`, екран «Оновіть застосунок» (426).
- Навігація Navigation 3 зі стеком на вкладку; `TenantUi` для соло й студії.
- Готово, коли:
  - без мережі видно останні завантажені «Сьогодні» й «Тиждень», а кнопки змін неактивні;
  - після повернення мережі відкритий екран перезапитується й показує зміни та видалення.
- Стан (2026-12-07, уточнено після рев'ю віхи 1.2): **частково виконано** (локальні коміти в `main` репозиторію `nails-android`; PR, рев'ю й CI на GitHub — після появи віддаленого репозиторію). Прогін на пристрої виконано (Android 16, лише «Сьогодні»; Android 10 — ні). Обидві невиконані частини критерію — «Тиждень» без мережі й неактивні офлайн кнопки змін — перенесено в «Готово, коли» задачі 1.4.2 (зроблено там на справжніх екранах з тестами; що вдалося перевірити на пристрої — у стані 1.4.2). Що зроблено й де лежить — арх. 10.13. Коротко:
  - усі модулі 10.2; фічі без екранів (`clients`, `services`, `rules`, `stats`, `agent`, `inbox`) порожні й уже підключені до `:app`;
  - кеш `GET /calendar` у Room 3 (`:core:database`, `CalendarRepository`): «Сьогодні» тепер читає календар, а не `GET /appointments` (на картці немає ціни — календар її не віддає); оновлення замінює весь період, тож видно зміни й видалення (тести DAO, репозиторію й `TodayViewModelTest`);
  - `RefreshCoordinator` (передній план, повернення мережі з повторами, точки входу `onRealtimeEvent()` для 1.4.7 і `onPushRefresh()` для 1.4.6), екран перечитує дані лише поки видимий; `ConnectivityMonitor` (мережа системи + чи відповідає сервер), банер «Офлайн · оновлено о …», `LocalNetworkStatus.canEdit` для кнопок змін;
  - `problem+json`: `Problem.extensions`, `ProblemCode`, `ApiError.toUserError()`; 426 → екран «Оновіть застосунок» з переходом у Google Play;
  - вкладки «Сьогодні» | «Ще» зі стеком на кожну (Navigation 3), ViewModel-и екранів прив'язані до сесії; `TenantUi` з `GET /me` зберігається в сесії й оновлюється; вихід перенесено на «Ще»;
  - фікстури контракту доповнено `GET /calendar` і помилками 412/426/428/429 з тестів сервера 1.2.7; формат уже використаних відповідей після 1.2.7 не змінився.
  - Перевірка: `./scripts/check-design-tokens.sh && ./gradlew lint test assembleDebug` — зелено (lint без зауважень у 18 модулях, 108 unit-тестів, повний прогін з `--rerun-tasks` ≈ 2 хв).
  - Прогін на пристрої (2026-12-06, Android 16, Xiaomi з HyperOS 3; Android 10 — ні; деталі — у 1.1.9): без зв’язку із сервером холодний старт показує кеш «Сьогодні» з банером «Офлайн · оновлено о …»; після відновлення зв’язку застосунок сам повторює запити (через 15, 30, 60 с), банер зникає, а запис, створений через публічний API поки телефон був офлайн, з’являється без дій користувача; скасований на сервері запис зникає після повернення застосунку на передній план. Реальні `ConnectivityManager` і `ProcessLifecycleOwner` працюють. Не перевірено на пристрої: «Тиждень» (екрана ще немає) і неактивні кнопки змін (кнопок ще немає).
  - Не виконано: екрана «Тиждень» немає — це 1.4.2; дані для нього (будь-який період до 42 днів) уже кешуються й перевірені тестом репозиторію. Кнопок змін у 1.4.1 ще немає — неактивність офлайн перевірено лише Compose-тестом механізму (`OfflineUiTest`), а не на справжніх кнопках. Обидва пункти — у «Готово, коли» 1.4.2.

**1.4.2 Розклад і записи** · AND · залежить від: 1.4.1, 1.2.5
- Екрани «Сьогодні» (день), «Тиждень», деталі запису з усіма діями, створення й редагування запису з вільними вікнами (`STAFF`, зірка `recommended`, попередження поза графіком), «Записи» з фільтрами.
- Готово, коли:
  - всі дії з деталей запису працюють проти staging, а конфлікт слоту показує альтернативи;
  - без мережі видно останні завантажені «Сьогодні» й «Тиждень», а кнопки змін (дії запису, створення, редагування) неактивні — на справжніх екранах, з тестом і прогоном на пристрої (перенесено з 1.4.1).
- Що вже дає 1.2.5 (арх. 7.19): `GET /appointments/{id}`, `POST /appointments` (`Idempotency-Key`; `client_id` або `client {name, phone?}`; без `staff_id` — сам учасник; поза графіком — 422 `outside_hours_confirmation_required`, повтор з `outside_hours: true`), `PATCH /appointments/{id}` (`If-Match`; `staff_note`, `final_price_amount`), дії `confirm|decline|cancel|complete|no-show|reschedule` (`If-Match` необов'язковий; недозволена дія — 422 `invalid_status_transition` з `appointment_status`; 409 `conflict` — перечитати запис). Відповідь кожної дії — запис після неї; у записі є `outside_hours`, `cancelled_*`, `confirmed_at`.
- Що вже дає 1.2.4 (арх. 6.8): `GET /api/v1/availability?service&addons[]&staff=any|id&from&to` (до 42 днів) — уся сітка майстра з `recommended` (зірка), `staff_ids` у порядку призначення для «будь-якого» (лише власник), `staff[]` з тривалістю й ціною кожного майстра.
- Що вже дає 1.4.1 (арх. 10.13): «Сьогодні» на кешованому `GET /calendar` (`TodayViewModel`, `CalendarRepository`) — таймлайн з робочим часом і перервами будується з тих самих `CalendarDay`; «Тиждень» — `CalendarRepository.observeCached/refresh` з діапазоном пн–нд і той самий шаблон видимості (`onVisible`/`onHidden`, `RefreshCoordinator`); «Записи» — `AppointmentsRepository` (онлайн, `GET /appointments`). Екрани додаються в `scheduleEntries()`, переходи — `LocalNavigator`. Кнопки змін — `enabled = LocalNetworkStatus.current.canEdit`; PATCH — з `HEADER_IF_MATCH` (412 → перечитати, `UserError.Stale`), `POST /appointments` — з `HEADER_IDEMPOTENCY_KEY`; 409 `slot_taken` — `Problem.extensions["alternatives"]`. Чипи майстрів — за `LocalTenantUi.current.showsStudioControls` (календар уже містить усіх майстрів власника).
- Стан (2026-12-06): **частково виконано** — екрани, дії й офлайн зроблено й перевірено тестами та проти локального сервера; staging немає, а візуальної перевірки на пристрої не вийшло (нижче). Локальні коміти в `main` репозиторію `nails-android` (`12e3f2a` — екрани й дані, `6a9e54e` — `singleTop` і посилання, `36e127c` — дрібне доведення дня); PR, рев'ю й CI на GitHub — після появи віддаленого репозиторію. Що зроблено й де лежить — арх. 10.14. Коротко:
  - «Сьогодні»: таймлайн дня (робочий час, записи, перерви, вільний час — дотик відкриває форму, лінія «Зараз»), минулі записи приглушені, поточний виділено (зауваження з перевірки 1.4.1); банер «Очікують підтвердження (N)»; чипи майстрів власника студії; FAB «Новий запис». «Тиждень» — сім колонок з кешу, дотик відкриває день. Деталі запису з усіма діями й нотаткою, форма нового запису й перенесення з вікнами `STAFF` (зірка `recommended`), «Інший час» з попередженням, підтвердженням поза графіком і альтернативами на 409. «Записи» з фільтрами, пошуком і фільтром майстра.
  - Офлайн: «Сьогодні» й «Тиждень» — з кешу під банером; дії, нотатка, форма й дотик по вільному часу неактивні, FAB прихований; деталі, яких не завантажували, показують блок із кешу без дій. Перевіряє Compose-тест справжніх екранів `ScheduleOfflineUiTest`.
  - `MainActivity` — `singleTop` (зауваження з перевірки 1.4.1: дублікати при запуску не з лаунчера), посилання `AppLink` для push і віджета.
  - Перевірка: `./scripts/check-design-tokens.sh && ./gradlew lint test assembleDebug` — зелено (lint без зауважень у 17 модулях, 183 unit-тести, 1 пропущений — `LiveServerCheckTest` без адреси сервера). «Проти staging» замінено перевіркою проти окремого локального стека `nails-server` (`main` 2232a54, compose-проєкт `nails-andqa`, порт 8091): `LiveServerCheckTest` — зелений (усі дії деталей, 409 з альтернативами, поза графіком, 412, підтвердження й відхилення онлайн-записів); з того самого стека записано фікстури `ServerContractV0Test`.
  - Пристрій (2026-12-06, Xiaomi з HyperOS, Android 16): debug-APK (адреса API `127.0.0.1:8090`, як у попередній збірці, сервера там немає — застосунок офлайн) встановився з першої спроби, `am start` запускає без збоїв; повторні `am start` (з посиланнями на тиждень і запис і без них) — «intent has been delivered to currently running top-most instance», у задачі одна `MainActivity` — дублікатів немає. За logcat застосунок увійшов зі збереженою сесією, екран тижня запросив `GET /calendar` пн–нд, запит не дійшов (офлайн), збоїв немає. **Знімків екрана немає:** екран телефона весь час вимкнений і заблокований (`mAwake=false`, keyguard), а розбудити його можна лише введенням, яке заборонено; тож вигляд «Сьогодні»/«Тиждень» офлайн і неактивних кнопок на пристрої не перевірено. Android 10 — ні.
  - Не зроблено: «Написати» в деталях і статус нагадування (етап 2); ~~FAB «Новий запис» доведеться перенести у верхню панель, коли 1.6 додасть мікрофон~~ — не знадобилось: у 1.6.1 мікрофон став кнопкою в нижній панелі (арх. 10.25).
  - Виправлення після приймання віхи 1.4 (2026-12-07): власний час запису у вікнах перенесення більше не зайнятий — сервер приймає `exclude_appointment_id` у `GET /api/v1/availability` (лише видимий учаснику запис, інакше 422; `StaffAvailabilityTest`, матриця ізоляції, арх. 6.8), форма перенесення передає id запису (`AppointmentFormViewModelTest`, `MasterNetworkDataSourceTest`, `LiveServerCheckTest` проти окремого стека).

**1.4.3 Клієнти** · AND · залежить від: 1.4.1, 1.2.6 · ‖ 1.4.2
- Список, пошук, картка, чорний список із причиною, об'єднання й роз'єднання.
- Готово, коли пошук «Лєна» знаходить Олену, а блокування з застосунку впливає на сторінку запису.
- Що вже дає 1.2.6 (арх. 7.20): `GET /clients` (сторінки; `?q=` — одна сторінка найкращих збігів; `blocked=1`), `GET/PATCH /clients/{id}` (`If-Match`), `POST /clients` (номер іншого клієнта — 422 `errors.phone`), `POST /clients/{id}/block` {reason} і `/unblock`, `GET /clients/{id}/history`, `POST /clients/merge` → `id` склейки, `POST /client-merges/{id}/revert` (відмова — 422 `errors.merge`). Чорний список і склейка — лише власник (майстру студії — 403; кнопки показувати за `TenantUi`); майстер студії бачить лише своїх клієнтів. «Лєна» вже знаходить Олену на сервері.
- Що вже дає 1.4.1 (арх. 10.13): порожній модуль `:feature:clients`, уже підключений до `:app`; вкладка «Клієнти» — новий рядок у `TopLevelDestination` (між «Сьогодні» і «Ще») і `clientsEntries()` у `MainScaffold`.
- Стан (2026-12-06): **виконано локально** — обидві частини «Готово, коли» перевірено проти окремого локального стека сервера (staging немає); на пристрої лише встановлення й запуск, екранів клієнтів там не видно (нижче). Локальний коміт `babc124` у `main` репозиторію `nails-android`; PR, рев'ю й CI на GitHub — після появи віддаленого репозиторію. Що зроблено й де лежить — арх. 10.15. Коротко:
  - вкладка «Клієнти»: пошук (на сервері, від двох символів), фільтр «Чорний список», список сторінками, «Новий клієнт»; картка з дзвінком, чорним списком і причиною, лічильниками, нотатками, історією записів і «Записати»; форма нового клієнта й зміни (PATCH лише змінених полів з `If-Match`); «Об'єднати» з пошуком кандидатів і підтвердженням; «Роз'єднати» в картці; рядок клієнта в деталях запису відкриває картку. Чорний список і склейка — лише власнику (`TenantUi`).
  - Відхилення: склейки, зроблені на пристрої, зберігаються в кеші Room (`client_merges`, БД кешу версії 2, очищення при виході), бо API не має списку склейок клієнта, а `id` склейки є лише у відповіді на неї. Склейку з іншого пристрою «Роз'єднати» не можна — для цього серверу потрібен `GET /clients/{id}/merges` чи поле в картці.
  - Перевірка: `./scripts/check-design-tokens.sh && ./gradlew lint test assembleDebug` — зелено (lint без зауважень у 17 модулях; 223 unit-тести, з них 2 пропущені — `LiveServerCheckTest` без адреси сервера). `NAILS_LIVE_API=http://localhost:8091/ … --tests '*LiveServerCheckTest'` проти окремого стека `nails-server` (`main` 5c00fa8, compose-проєкт `nails-andqa`) — 2 тести зелені: «Лєна» знаходить «Олена Демо»; блокування з застосунку → публічний `POST /bookings` (його шле сторінка запису) з номером клієнта дає 422 `contact_master`, після розблокування — 201; створення, зайнятий номер, PATCH і 412, склейка, роз'єднання й повторна відмова. З того самого стека записано фікстури клієнтів для `ServerContractV0Test`.
  - Пристрій (Xiaomi, HyperOS, Android 16): встановлення з першої спроби, запуск без збоїв, `GET /me` дійшов до сервера через `adb reverse` (401 на токен від видаленого стека → екран входу). Увійти без введення не можна, екран вимкнений і заблокований — знімки чорні, вигляд клієнтів на пристрої не перевірено. Android 10 — ні.
  - Не зроблено: мітки «AI вимкнено», «кандидат», «Увімкнути AI» й канали клієнта (даних немає до 2.1.1 і етапу 2), «Написати» (етап 2); сама веб-сторінка запису в браузері не відкривалась — перевірено її API.

**1.4.4 Послуги, графік, правила** · AND · залежить від: 1.4.1, 1.2.1–1.2.3 · ‖ 1.4.2, 1.4.3
- Форма послуги: спершу пошук у довіднику (`GET /catalog/services`, за назвою й синонімами) або «Своя послуга» з необов'язковою категорією (арх. 4.3.1, 10.4); далі тип, комбо, додаткові, перерва після, розмовні назви; для власника студії — перевизначення.
- Тижневий шаблон із кількома інтервалами, винятки, правила запису та періоди. API готове з 1.2.2 і 1.2.3 (арх. 7.17, 7.18): помилки полів приходять як `errors` з ключами `intervals.N.start`, `date_from`, `rules` тощо.
- Готово, коли зміни на телефоні одразу змінюють вікна на сторінці запису (кеш доступності інвалідовано).
- Стан (2026-12-06): **виконано локально** — «Готово, коли» перевірено проти окремого локального стека сервера (staging немає); на пристрої лише встановлення й запуск, нових екранів там не видно (нижче). Локальний коміт `60b21ba` у `main` репозиторію `nails-android`; PR, рев'ю й CI на GitHub — після появи віддаленого репозиторію. Що зроблено й де лежить — арх. 10.16. Коротко:
  - «Ще» → «Послуги»: групи за категоріями довідника, порядок («Вище» / «Нижче») і ввімкнення в меню власника; форма послуги — пошук у довіднику за назвою й синонімами або «Своя послуга» з необов'язковою категорією, далі тип, тривалість, ціна, перерва після, склад комбо із сумою складових, додаткові (для додаткової — до яких послуг), розмовні назви, для власника студії — хто виконує й за якою ціною й тривалістю; видалення (409 — назви комбо).
  - «Графік роботи»: тижневий шаблон із кількома проміжками й перервами на день з дати «Діє з», майбутні версії, винятки (вихідний, інші години, додатковий час, зайнятість) на дату чи період; помилки `intervals.N…` — під своїм рядком. Власнику студії — вибір майстра. Після зміни графіка застосунок у фоні перечитує кешовані дні «Сьогодні» й «Тиждень».
  - «Правила запису»: підтвердження, крок, ущільнення з N, мінімальний час, горизонт, перерви, «будь-який майстер» (студія), нагадування; періоди з іншими правилами («як у загальних» для решти). Послуги й правила змінює лише власник, майстер студії бачить їх лише для читання. Офлайн усе лише для читання.
  - Перевірка: `./scripts/check-design-tokens.sh && ./gradlew lint test assembleDebug` — зелено (lint без зауважень у 17 модулях; 279 unit-тестів, з них 3 пропущені — `LiveServerCheckTest` без адреси сервера). `NAILS_LIVE_API=http://localhost:8091/ … --tests '*LiveServerCheckTest'` проти окремого стека `nails-server` (`main` 0376557, compose-проєкт `nails-andqa`, кеш доступності ввімкнено) — 3 тести зелені, зокрема новий: вікна публічного API сторінки запису, прочитані до зміни (кеш уже тримає стару відповідь), одразу після зміни з застосунку стають іншими — вихідний і його видалення, інші години та зміна винятку з `If-Match`, новий тижневий шаблон з дати, довша послуга й вимкнений онлайн-запис (422), інші загальні правила, період і його розширення; наприкінці все повертається. З того самого стека записано фікстури `ServerContractV0Test` (довідник, послуги, налаштування майстра, шаблон, винятки, правила, періоди й їхні 409/422).
  - Пристрій (Xiaomi, HyperOS, Android 16): встановлення з першої спроби, запуск без збоїв (`FATAL` — 0). Сесія на телефоні недійсна (екран входу), увійти без введення не можна, екран вимкнений і заблокований — знімок чорний; вигляд нових екранів на пристрої не перевірено (переглянуто рендер Robolectric). Android 10 — ні.
  - Не зроблено: перетягування для порядку (меню «Вище» / «Нижче»), «Відв'язати від довідника», різні години на різні дні тижня в одному винятку (два винятки), окреме видалення майбутньої версії шаблону (у API немає), надсилання нагадувань (етап 2). `POST /services` без ідемпотентності й `PUT /staff/{id}/services` без `If-Match` — обмеження API (арх. 10.16).

**1.4.5 Лендінг, профіль, статистика, налаштування** · AND · залежить від: 1.4.1, 1.3.1, 1.2.10, 1.2.12; 1.5.1 — лише для пункту «кредити у %» · ‖ 1.4.2–1.4.4
- Проста форма лендінгу із завантаженням портфоліо й публікацією.
- Екран «Профіль» (арх. 10.4): назва, місто, адреса, точність показу адреси, публічний телефон, Instagram, Viber (`PATCH /tenant`).
- «Поділитись» винесено в окрему задачу 1.4.10.
- Статистика; налаштування (профіль, сповіщення, голос — заготовка); кредити у % (`GET /usage` з 1.5.1; якщо 1.5.1 ще не готова, пункт переходить у віху 1.6). **`GET /usage` є з 1.5.1 (арх. 8.11):** `{"data": {"remaining_percent": 72, "state": "ok|low|critical|exhausted", "period_ends_on": "2026-12-31", "ai_daily_limit_reached": false}}`, однаково для всіх учасників; підпис — «AI і SMS: залишилось 72%»; демо-кабінет dev має ліміт з наступного `up` (`demo:seed`).
- Готово, коли зміна адреси чи контактів у профілі видна на лендінгу після purge, а статистика джерел показує `qr`, `link` і `ig` окремо.
- Від 1.3.1 (арх. 7.23): `GET/PUT /tenant/landing` (PUT — уся редагована частина одразу: `accent_color` з `accent_presets`, `headline`, `about`, `contacts[{kind, visible}]`, `services[{service_id, visible}]`, `blocks`, `indexable`), `POST /tenant/landing/publish`, `POST|DELETE /tenant/landing/photos/{hero|avatar}` (multipart `photo`, JPEG/PNG/WebP до 8 МБ, 320–6000 пікселів; HEIC конвертувати в JPEG на пристрої), `GET|POST /portfolio`, `PATCH|DELETE /portfolio/{id}`, `PUT /portfolio/order`. Фото спершу `processing` — перечитати через кілька секунд. Slug — `PATCH /tenant` з `slug` (422 «Ця адреса вже зайнята»); зміни пише лише власник.
- Від 1.2.10 (арх. 7.22): `GET /stats/summary?from&to&staff` (період до 366 днів) віддає записи за статусами, `cancellations.by_client|by_staff|by_other`, `revenue_amount` і `average_check_amount` (копійки, `null` без виконаних), `top_services`, `sources` (`source` + `referral_src`: `qr`, `link`, `ig`, `tg` чи `null`) і `clients.new|returning`; розріз за майстрами — той самий запит з `staff` (лише власник, майстру студії сервер завжди віддає його власну статистику).
- Від 1.2.9 (арх. 7.21): для «Майстри» в налаштуваннях власника студії (арх. 10.8) є `GET /staff` і `PATCH /staff/{id}` (`If-Match`; `is_active`, `is_bookable`, `position`, ім'я, колір); 403 `tenant_suspended` (кабінет призупинено) варто показувати окремим текстом на вході й у будь-якому запиті.
- Стан (2026-12-07, після виправлень приймання віхи 1.4): **виконано локально** — «Майстри» й режим соло / студія додано (останній пункт нижче). Обидві частини «Готово, коли» перевірено тестами й проти окремого локального стека сервера (staging і Cloudflare немає); на пристрої нових екранів не видно (вхід потребує введення). Локальний коміт `0b6859f` у `main` репозиторію `nails-android`; PR, рев'ю й CI на GitHub — після появи віддаленого репозиторію. Що зроблено й де лежить — арх. 10.20. Коротко:
  - «Профіль»: назва, місто, адреса, «повністю / лише місто», публічний телефон, Instagram, Viber; `PATCH /tenant` лише змінених полів з `If-Match`, помилки під полями, 412 — перечитати зі збереженням введеного. Відкривається з «Ще», «Налаштувань», «Поділитись» («Додати … у профілі», борг 1.4.10 закрито) і з лендінгу;
  - «Лендінг»: стан публікації, «Відкрити», адреса `/{slug}`, обкладинка й аватар (фото з галереї → JPEG без EXIF на телефоні, HEIC теж), підзаголовок і опис, 8 пресетів акценту, блоки, показ і порядок контактів і послуг, індексація, «Зберегти» (`PUT` цілком) і «Опублікувати» (зберігає спершу); «Портфоліо»: до 30 фото, кілька за раз, підпис, «Вище / Нижче», видалення, перечитування `processing`;
  - «Статистика» (`:feature:stats`): тиждень / місяць / рік зі стрілками, власнику студії — розріз за майстром; записи за статусами, скасування (ким), неявки, виручка й середній чек, топ послуг, джерела (QR-код, посилання й Instagram окремими рядками з відсотком), нові й повторні клієнти; перечитування на сигнали realtime;
  - «Налаштування»: профіль, кредити AI і SMS у % (`GET /usage` — 1.5.1 уже в `main` сервера, тож без прапорця; без відповіді рядок прихований), «Сповіщення в Android» (системний екран), «Голос» — сервер / Android, утримувати / натиснути (заготовка, зберігається на телефоні для віхи 1.6); 403 `tenant_suspended` має свій текст на вході й на будь-якому екрані;
  - перевірка: `./scripts/check-design-tokens.sh && ./gradlew lint test assembleDebug` — зелено (lint без зауважень; 387 unit-тестів, з них 6 пропущені — `LiveServerCheckTest` без адреси сервера). Нова залежність — Coil 3.6.3 (`coil-compose`, `coil-network-okhttp`, уже в арх. 2.4);
  - критерії проти сервера (окремий стек `nails-server`, `main` 3301194; замість staging): `LiveServerCheckTest.profileAndLandingChangesShowOnThePublicPage` — адреса й контакти, змінені мережевим шаром застосунку, одразу на `/{slug}`, «лише місто» прибирає вулицю, чернетку не видно до публікації, фото портфоліо оброблено й показано, після видалення зникло; purge-задачі Horizon виконав (без Cloudflare — лише журнал, тож «після purge» на сервері дасть та сама подія). Джерела `qr`, `link`, `ig` окремо — `StatsUiTest` (справжній екран), фікстура `stats_summary_200.json` з цього стека й `shareLinksOpenTheBookingPageAndCountTheirSource` (1.4.10). Усі шість live-тестів на цьому коміті сервера — зелені;
  - пристрій: той самий APK, що й у 1.4.7 (встановлення з першої спроби, запуск без збоїв, екран «Вхід»); нових екранів без входу не відкрити — на пристрої **не перевірено**, переглянуто скриншот-тести Robolectric. Android 10 — ні;
  - виправлення після приймання віхи 1.4 (2026-12-07, арх. 10.20): «Налаштування» → «Режим роботи» соло / студія для власника (`PATCH /tenant {mode}` з `If-Match`, далі `GET /me` → `TenantUi`; «соло» з кількома активними майстрами — текст сервера 422) і «Майстри» / «Майстер» для власника студії (`GET /staff`, `PATCH /staff/{id}` з `If-Match`: ім'я, опис, колір, порядок «Вище» / «Нижче», онлайн-запис, робота в студії). Перевірено: `StudioSettingsViewModelTest`, `StudioSettingsUiTest`, скриншот-тести, `ServerContractV0Test` на 5 нових записаних фікстурах, `LiveServerCheckTest.theModeAndTheMastersWorkAgainstTheServer` проти окремого стека (`main` сервера `b0fcb00`). На пристрої не перевірено (вхід потребує введення). Нових майстрів у застосунку не додати — їх поки додає оператор (`tenant:staff:add`);
  - не зроблено: власний HEX-колір акценту (лише пресети); майстер і послуга фото портфоліо; налаштування сповіщень за типами (після push 1.4.6); AI-налаштування й журнал дій (віха 1.6); координати адреси (`lat`/`lng`) не змінюються.

**1.4.6 Push** · AND/BE · залежить від: 1.4.1, Firebase-проєкт (Z8)
- `POST/DELETE /me/devices`; FCM-канал на `kreait/laravel-firebase` 7.3.0 (data-only); `staff_notifications` і API сповіщень.
- Канали сповіщень Android, дозвіл `POST_NOTIFICATIONS`, дії «Підтвердити» / «Відхилити» через WorkManager.
- Видалення токена на `UNREGISTERED`. Crashlytics.
- Від 1.5.1 (арх. 8.11, 9.3): таблиця `staff_notifications` уже є (з `dedupe_key`), записи в неї пише `Notifications\Actions\NotifyTenantOwners` (`credits.low`, `usage.report`); push — контракт `Notifications\Contracts\StaffPush` (зараз `LogStaffPush`, лише журнал): тут — реалізація FCM (і `pushed_at`), реєстрація пристроїв і `GET /notifications`, `POST /notifications/read`. Нові види — у `StaffNotificationType` і CHECK `staff_notifications_type_check` (вже містить усі види арх. 9.3).
- Від 1.2.5 (арх. 7.19): події для push уже є — `Booking\Events\AppointmentChanged` (вид зміни й актор: push лише на запис чи зміну клієнтом, арх. 9.3) і `AppointmentPendingOverdue` (одне нагадування на запис, ставить `appointments:autocomplete`); слухачів поки немає. «Підтвердити» / «Відхилити» з сповіщення — `POST /appointments/{id}/confirm|decline` (повтор дає 422 `invalid_status_transition`, а не подвійну дію).
- Що вже дає 1.4.1 (арх. 10.13): FCM `refresh` → `RefreshCoordinator.onPushRefresh()` (формат payload визначити тут; кеш «Сьогодні»/«Тиждень» у фоні — `CalendarRepository.refresh()`); перехід із push — ключ у стек вкладки через `AppNavigationState.navigate()`; при виході токен пристрою треба видалити разом з очищенням кешу (`AccountDataCleaner`).
- Готово, коли:
  - веб-запис дає push із правильним текстом і відкриває деталі;
  - кнопка «Підтвердити» в сповіщенні змінює статус без відкриття застосунку;
  - у payload немає телефону.

**1.4.7 Realtime в Android** · AND · залежить від: 1.2.11, 1.4.1
- Серверна частина (`RealtimePublisher`, `POST /realtime/token`, топіки) — у 1.2.11.
- Від 1.2.11 (арх. 7.7): `POST /api/v1/realtime/token` → `{token, expires_at, subscribe_url, topics}`; відкривати `subscribe_url` (GET, `Accept: text/event-stream`) з `Authorization: Bearer <token>`; `readTimeout` OkHttp > 25 с (heartbeat 25 с, типовий `readTimeout` 10 с обірве потік); новий токен — перед кожним підключенням (хаб закриває потік на 80–100 % залишку строку токена, ≤ 1 год); 401 — взяти новий токен, 403 `tenant_suspended`/`forbidden` — не перепідключатися. Події: `event: calendar.changed`, `data: {"from":"Y-m-d","to":"Y-m-d"|null}` — для власника одна подія на зміну, хоч би скільки майстрів вона зачепила. Історії немає: після перепідключення — перезапит відкритого екрана.
- `RealtimeClient` (OkHttp SSE, перепідключення, Bearer, токен підписника з `POST /realtime/token`); `calendar.changed` → перезапит відкритого екрана.
- Якщо спайк обрав запасний варіант — реалізується клієнт для нього.
- Готово, коли запис зі сторінки з'являється у відкритому застосунку без ручного оновлення (≤ 3 с на staging), а токен тенанта A не отримує подій B.
- Що вже дає 1.4.1 (арх. 10.13): `RefreshCoordinator.onRealtimeEvent(type, data)` перетворює `calendar.changed {from, to}`, `conversation.message`, `notification.created` на сигнали; відкритий «Сьогодні» вже перечитує показаний день, якщо він у діапазоні. Підключення SSE варто тримати, лише поки застосунок на передньому плані (`ProcessLifecycleOwner`, як у `DefaultRefreshCoordinator`).
- Стан (2026-12-06): **виконано локально** — обидві частини «Готово, коли» перевірено проти окремого локального стека сервера (staging немає) і тестом застосунку; на пристрої — лише встановлення й запуск (нижче). Локальний коміт `1130f13` у `main` репозиторію `nails-android`; PR, рев'ю й CI на GitHub — після появи віддаленого репозиторію. Що зроблено й де лежить — арх. 10.19. Коротко:
  - `RealtimeClient` (OkHttp SSE 5.5.1, `okhttp-sse` з BOM): токен підписника в `Authorization`, `readTimeout` 60 с, без `callTimeout` і без interceptor-ів API, спільний пул з'єднань;
  - `RealtimeSubscription`: потік лише в сесії, на передньому плані й з мережею; новий токен на кожне підключення; 401 хаба — новий токен; паузи 1 с → 60 с; 403 `tenant_suspended`/`forbidden`, 401 і 426 зупиняють спроби; `calendar.changed` → `RefreshCoordinator`, а потік, відкритий знову після обриву, перечитує відкритий екран повністю (`onRealtimeResumed()`);
  - перевірка: `./scripts/check-design-tokens.sh && ./gradlew lint test assembleDebug` — зелено (342 unit-тести, з них 5 пропущені — `LiveServerCheckTest` без адреси сервера); `RealtimeAppTest` — запис з'являється на відкритому «Сьогодні» без оновлення (MockWebServer як API й хаб, справжній граф Hilt і OkHttp SSE);
  - «≤ 3 с на staging» замінено локальним стеком `nails-server` (`main` 3301194, з Horizon): `LiveServerCheckTest` — `calendar.changed` через 243 мс (повторно — 902 мс) після публічного запису; токен демо-тенанта не отримав подій `demo-studio`, і навпаки. Решта чотирьох live-тестів на цьому коміті сервера теж зелені;
  - пристрій (Xiaomi, HyperOS, Android 16): debug-APK з адресою `localhost:8091` встановився з першої спроби, запуск без збоїв (`FATAL` — 0); телефон був розблокований, знімок — екран «Вхід». Сесія від попереднього стека недійсна, увійти без введення не можна, тож потік на пристрої **не перевірено**; без входу застосунок не шле жодного запиту, зокрема `POST /realtime/token`. Android 10 — ні;
  - не зроблено: перевірка через Cloudflare Tunnel (1.1.10); у фоні потоку немає — це push (1.4.6).

**1.4.8 Вхід через SMS-код** · BE/AND · залежить від: 1.2.7, TurboSMS (Z11) · умовна: без TurboSMS лишається консольний код
- `POST /auth/otp` з однаковою відповіддю 202, хеш коду в `redis-cache`, ліміти, `system_costs`.
- SMS Retriever в Android, якщо формат SMS підтверджено.
- Ковзне продовження токена, `switch-tenant`.
- Готово, коли вхід працює без оператора, на незареєстрований номер SMS не йде, а відповідь не відрізняється.

**1.4.9 Тести й release-збірка** · AND · залежить від: 1.4.1–1.4.7, 1.4.10
- Unit-тести ViewModel (Turbine), DAO (Robolectric, `sdk=36`), Compose UI основних екранів, `mockwebserver3` для репозиторіїв.
- Підписаний release AAB у CI.
- Готово, коли CI зелений, а release-збірка встановлюється й працює зі staging.
- Стан (2026-12-06): **частково виконано**. Тести й release-збірку з підписом у CI зроблено, усі кроки CI прогнано локально. Друга частина «Готово, коли» не виконана: release-збірку на пристрій не встановлено (телефон відхилив обидві спроби без підтвердження), а staging немає (1.1.10). Локальний коміт `b55b55f` у `main` репозиторію `nails-android`; PR, рев'ю й запуск CI на GitHub — після появи віддаленого репозиторію. Що зроблено й де лежить — арх. 10.22. Коротко:
  - тести: репозиторії `:core:data` через mockwebserver3 на справжньому графі Hilt з записаними відповідями сервера (`RepositoriesOverHttpTest`), DAO склейок клієнтів (`ClientMergeDaoTest`), `AppViewModelTest` і `ShareQrViewModelTest` на Turbine; разом 440 unit-тестів, 6 пропущено (`LiveServerCheckTest` без адреси сервера). ViewModel, DAO, Compose UI основних екранів і віджет уже мали тести з 1.4.1–1.4.12;
  - release: R8 і стиснення ресурсів. Власних правил R8 не знадобилося — рефлексію (kotlinx.serialization, ключі Navigation 3, Retrofit, WorkManager, Glance) покривають правила бібліотек, перевірено на `seeds.txt` / `mapping.txt`. Мапінг є в AAB;
  - підпис — з властивостей Gradle чи змінних оточення `NAILS_RELEASE_*`, ключ поза репозиторієм; без них збірка непідписана;
  - CI, джоб `release`: `bundleRelease assembleRelease`; `scripts/check-release-apk.sh` (не debuggable, без debug-хоста віджета, лише HTTPS); підпис ключем із секретів `ANDROID_UPLOAD_*`; артефакт з AAB, APK і мапінгом. Публікації немає.
  - Перевірка:
    - `./scripts/check-design-tokens.sh && ./gradlew lint test assembleDebug` — зелено;
    - `./gradlew :app:bundleRelease :app:assembleRelease` — зелено з тимчасовим ключем поза репозиторієм і без ключа;
    - `check-release-apk.sh` — пройшов (на debug-APK для контролю падає);
    - `apksigner verify` / `jarsigner -verify` — підписано.
  - Не виконано:
    - встановлення release на пристрій: release має окремий `applicationId`, тож потрібне підтвердження на телефоні, а натиснути його нікому. Обидві спроби — `INSTALL_FAILED_USER_RESTRICTED`;
    - робота зі staging: staging і домену немає, release-адреса API — заглушка;
    - шляхи після входу в мінімізованій збірці на пристрої;
    - запуск workflow на GitHub: немає віддаленого репозиторію й секретів замовника (upload key для Play App Signing).
  - Виправлення після приймання віхи 1.4 (2026-12-07, арх. 10.9, 10.22): фікстури сторінок записів перезаписано з окремого стека (бракувало `outside_hours`, `referral_src`, `confirmed_at`, `cancelled_*`), `ServerContractV0Test` перевіряє ці поля, хибний рядок README фікстур виправлено; усі фікстури звірено з `openapi.json` сервера (розбіжність лише в навмисно побудованій `tenant_share_telegram_200.json`). Журнал HTTP debug-збірки маскує `q`, `cursor` і `authorization` (`DebugInterceptorsTest`).

**1.4.10 Кнопка «Поділитись»** · AND · залежить від: 1.4.1, 1.2.12 · ‖ 1.4.2–1.4.5
- Одна кнопка «Поділитись» у верхній панелі головного екрана («Сьогодні»), стандартний `ModalBottomSheet` (арх. 10.10).
- Дані — з `GET /tenant/share`, остання відповідь зберігається в DataStore (лист і QR працюють без мережі).
- «Надіслати посилання на запис» — системне меню (`ACTION_SEND` + `createChooser`) з `booking_url`.
- «Показати QR-код» — на весь екран (ZXing core 3.5.4 з `qr_url`, підпис `qr_caption`), максимальна яскравість і `FLAG_KEEP_SCREEN_ON` на час показу.
- «Зберегти QR як картинку» — PNG 2048 × 2048 px з підписом і адресою в `Pictures/<назва застосунку>` через MediaStore, без дозволу на сховище (API 29+).
- Посилання на месенджери: Viber і Instagram (з профілю; якщо не заповнено — рядок «Додати … у профілі» веде на екран «Профіль»), «Копіювати посилання для біо Instagram» (`src=ig`).
- Рядок Telegram-бота прихований, поки `telegram == null`. Він з'являється без нового релізу, щойно сервер почне віддавати посилання (етап 2, 2.3.2): «Поділитися» і «Копіювати», позначка «Проблема з ботом», якщо `status` не `active`. Рядок «Підключити Telegram-бота» додає 2.3.5.
- Готово, коли:
  - QR, показаний на екрані й збережений картинкою, відкриває сторінку запису з `src=qr`, і запис видно в статистиці джерел як QR (перевірено на staging);
  - посилання з системного меню відкриває сторінку з `src=link`;
  - unit-тест генератора PNG декодує QR назад у `qr_url`; UI-тест листа з фейковою відповіддю показує й ховає рядки за `null` (зокрема Telegram);
  - без мережі лист і QR відкриваються з кешованої відповіді;
  - на пристрої з Viber посилання Viber відкриває чат майстра (результат записано в арх. 19).
- Стан (2026-12-06): **частково виконано**. Лист, QR, картинку, кеш і офлайн зроблено й перевірено тестами та проти локального сервера; staging немає, а на пристрої вигляд і дії не перевірено (нижче). Локальний коміт `bdcafd1` у `main` репозиторію `nails-android`; PR, рев'ю й CI на GitHub — після появи віддаленого репозиторію. Що зроблено й де лежить — арх. 10.18. Коротко:
  - кнопка «Поділитись» на корені «Сьогодні» відкриває стандартний `ModalBottomSheet` — сцену Navigation 3 (`SceneMetadata.bottomSheet()`);
  - пункти листа:
    - посилання на запис через `ACTION_SEND` + `createChooser`;
    - QR на весь екран — діалог над усім, разом із нижньою панеллю; на час показу максимальна яскравість і `FLAG_KEEP_SCREEN_ON`;
    - PNG 2048 × 2048 з підписом і адресою — у `Pictures/<назва>` через MediaStore без дозволу, потім Snackbar з «Поділитися»;
    - Viber і Instagram з профілю, а якщо не заповнено — «Додати … у профілі»; «Копіювати посилання для біо Instagram» (`src=ig`);
    - Telegram з'являється лише коли `telegram != null`, з позначкою «Проблема з ботом»;
  - остання відповідь `GET /tenant/share` лежить у DataStore з ключем сесії й стирається з акаунтом; QR будує ZXing core 3.5.4 на пристрої.
  - Перевірка: `./scripts/check-design-tokens.sh && ./gradlew lint test assembleDebug` — зелено (lint без зауважень; 328 unit-тестів, з них 4 пропущені — `LiveServerCheckTest` без адреси сервера).
  - Критерії проти справжнього сервера (замість staging — окремий локальний стек `nails-server`, `main` 758dea1, порт 8091): `NAILS_LIVE_API=http://localhost:8091/ … --tests '*LiveServerCheckTest'` — 4 тести зелені. Новий тест для кожного з посилань `qr_url`, `booking_url` і `instagram_bio_url` перевіряє, що:
    - сторінка запису відкривається, а `src` в адресі — свій;
    - запис через публічний API з цим `src` (як робить сторінка запису) додає 1 до джерела `qr`, `link` чи `ig` у `GET /stats/summary`.
  - Що PNG і екранний QR декодуються назад у `qr_url`, перевіряє `QrCodesTest`. UI-тест листа з фейковими відповідями (`ShareSheetTest`) показує й ховає рядки за `null`, зокрема Telegram. Без мережі лист і QR відкриваються з кешу: `ShareAppTest` у справжньому графі Hilt, `ShareViewModelTest`, `ShareRepositoryTest`. Фікстури `GET /tenant/share` записано з того самого стека.
  - Пристрій (Xiaomi, HyperOS, Android 16): встановлення з першої спроби, `am start` без збоїв (`FATAL` — 0). Телефон заблокований, увійти й відкрити лист без введення не можна, тож лист, QR, яскравість і збереження картинки на пристрої **не перевірено**. Viber на телефоні є, `viber://chat?number=…` система віддає `com.viber.voip/.api.URLSchemeHandlerActivity`, але відкриття чату майстра не перевірено (арх. 19).
  - Не зроблено:
    - ~~«Додати … у профілі» поки не відкриває екран~~ — відкриває з 1.4.5 (`ProfileKey`);
    - перехід з позначки «Проблема з ботом» на екран бота — етап 2 (2.3.5).
- Що вже дає 1.4.1 (арх. 10.13): верхня панель «Сьогодні» вільна для кнопки (вихід перенесено на «Ще»); лист — у `:feature:settings`, кешована відповідь має очищуватися в `AccountDataCleaner` (`:core:data`) разом з кешем календаря; «Додати … у профілі» — `LocalNavigator.current.navigate(…)` на ключ екрана «Профіль» (1.4.5). Відповідь `GET /tenant/share` загорнута в `{"data": …}` — `EnvelopeConverterFactory` її розгортає.

**1.4.11 Віджет розкладу на робочий стіл** · AND · залежить від: 1.4.1, 1.4.2 · ‖ 1.4.3–1.4.5, 1.4.10
- Вимога ТЗ («Віджет на робочий стіл»). Віджет на Jetpack Glance (точну версію зафіксувати в `libs.versions.toml`).
- Три режими, що перемикаються прямо у віджеті: «Сьогодні», «Завтра», «Тиждень». У перших двох — список записів (час, клієнт, послуга) і вільні проміжки; у «Тижні» — кількість записів і зайнятість по днях.
- Дані беруться з локального кешу календаря застосунку (той самий, що для офлайн-перегляду); оновлення — після синхронізації застосунку, з push/realtime-подій і періодично через WorkManager. Позначка часу останнього оновлення.
- Дотик до запису відкриває його в застосунку, до дня — екран цього дня. Змінний розмір, підтримка темної теми, кольори з теми.
- Без входу в застосунок віджет показує «Увійдіть», а не дані; після виходу дані з віджета зникають. У режимі студії майстер бачить лише свій розклад.
- Готово, коли:
  - віджет додається на робочий стіл на Android 10 і Android 14+, показує всі три режими й оновлюється після нового запису без відкриття застосунку;
  - після виходу з акаунта персональні дані у віджеті не лишаються (тест);
  - unit-тести стану віджета зелені.
- Стан (2026-12-06): **частково виконано**. Віджет, три режими, оновлення, вихід і тема зроблені й перевірені тестами. На пристрої перевірено лише стан без входу; Android 10 і справжній лаунчер — ні (нижче). Локальний коміт `60dd901` у `main` репозиторію `nails-android`; PR, рев'ю й CI на GitHub — після появи віддаленого репозиторію. Що зроблено й де лежить — арх. 10.21. Коротко:
  - модуль `:feature:widget`, Glance 1.2.0 і WorkManager 2.12.0 у `libs.versions.toml`. Перемикачі «Сьогодні» | «Завтра» | «Тиждень» прямо у віджеті, режим — окремо для кожного віджета;
  - день: записи (час, клієнт, послуги, статус) і вільний час. Вільний час рахує спільна з «Сьогодні» функція `StaffDay.freeTime()`, перенесена в `:core:model`. Тиждень: 7 днів від сьогодні, кількість записів і зайнятість у % зі смугою. Унизу — «Оновлено о …»;
  - дані — лише з кешу календаря. Віджет перемальовується, щойно змінюються кеш, сесія чи оформлення. На realtime/push і після входу дні віджета довантажуються, а WorkManager оновлює їх раз на 30 хв;
  - дотик відкриває запис або день у застосунку (`AppLink`). Розмір змінний, схема й тема — як у застосунку;
  - без входу — лише «Увійдіть». Майстер студії бачить лише свій розклад; власник студії — свій, а якщо не працює сам — усіх майстрів з іменами.
  - Критерії:
    - «оновлюється після нового запису без відкриття застосунку» — `ScheduleWidgetAppTest`: справжній граф Hilt, фонова робота, `GET /calendar` з MockWebServer і малювання віджета в RemoteViews. Без push (1.4.6) на телефоні це до 30 хв;
    - «після виходу персональних даних немає» — `ScheduleWidgetAppTest`, `ScheduleWidgetRenderTest`, `ScheduleWidgetSyncTest`;
    - unit-тести стану — `ScheduleWidgetStateTest`, `ScheduleWidgetContentTest` і `ScheduleWidgetColorsTest`.
  - Перевірка: `./scripts/check-design-tokens.sh && ./gradlew lint test assembleDebug` — зелено (lint без зауважень; 423 unit-тести, з них 6 пропущені — `LiveServerCheckTest` без адреси сервера).
  - Пристрій (Xiaomi, HyperOS, Android 16): встановлення з першої спроби, `FATAL` — 0, провайдер зареєстровано. Debug-хост `WidgetPreviewActivity` прив'язав віджет як лаунчер, і справжній віджет показав «Увійдіть» у темній схемі. Робота WorkManager поставилась і виконалась. Режими з даними на пристрої **не перевірено**: сесії немає, а вхід потребує введення. Android 10 і додавання через справжній лаунчер — ні: це можна зробити лише рукою.
  - Не зроблено: голосова кнопка (1.6.8); превью в пікері лаунчера (зараз іконка застосунку).

**1.4.12 Кольорові схеми** · AND · залежить від: 1.4.1 · ‖ 1.4.2–1.4.5, 1.4.10, 1.4.11
- Вимога ТЗ («Кольорові схеми»). Кілька кольорових схем застосунку, за замовчуванням — фіолетова (відтінок прототипу сторінки запису, `#7B5BD6`).
- Кожна схема — повна палітра Material 3 для світлої й темної теми, описана лише в `:core:designsystem`; екрани кольорів не задають (перевіряє наявний `check-design-tokens.sh`).
- Вибір схеми й режиму (світла / темна / як у системі) — у «Налаштуваннях», зберігається на пристрої, застосовується одразу без перезапуску. Віджет (1.4.11) бере ту саму схему.
- Стартовий набір: фіолетова (типова), рожева, синя, зелена, нейтральна сіра — уточнюється під час роботи над дизайном.
- Та сама назва схеми надалі використовується у веб-адмінці (етап 3, віха 3.2: теми shadcn/ui через CSS-змінні, типова — фіолетова). Колір акценту публічної сторінки майстра — окреме налаштування лендінгу, типове значення теж фіолетове.
- Готово, коли:
  - перемикання схеми змінює всі екрани й віджет, контраст тексту в кожній схемі й режимі не нижчий за WCAG AA (тест палітр);
  - новий користувач бачить фіолетову схему;
  - скриншот-тести ключових екранів проходять у кожній схемі.
- Стан (2026-12-06): **частково виконано**. Схеми, вибір, тест палітр і скриншот-тести зроблено; частину «змінює … віджет» з 1.4.11 перевірено тестами (віджет бере ту саму схему й перемальовується після зміни), а на пристрої вигляд не перевірено. Локальний коміт `b8b66bf` у `main` репозиторію `nails-android`; PR, рев'ю й CI на GitHub — після появи віддаленого репозиторію. Що зроблено й де лежить — арх. 10.17. Коротко:
  - п'ять схем (фіолетова — типова, рожева, синя, зелена, сіра) — повні палітри Material 3 для світлої й темної теми в `:core:designsystem`; їх згенеровано Material Color Utilities 0.4.0 скриптом `scripts/palettes` (лише інструмент розробника, результат закомічено);
  - «Ще» → «Налаштування» → «Оформлення»: схема зі зразком кольору й «Як у системі / Світла / Темна». Вибір зберігається на пристрої (DataStore, звичайний JSON), вихід його не скидає, і він застосовується одразу без перезапуску, разом з іконками системних панелей.
  - Критерії:
    - контраст: `ColorSchemesTest` — текст на всіх поверхнях і в усіх парах «on-колір / контейнер» не нижче 4,5:1, рамки — не нижче 3:1, у кожній схемі й режимі;
    - приглушені прозорістю минулі записи «Сьогодні» й «Тиждень» (1.4.2) падали до 2,6–4,4:1 — тепер їх приглушує колір;
    - новий користувач бачить фіолетову: `AppearanceTest` у справжньому графі Hilt;
    - перемикання змінює всі екрани: `AppearanceTest` — інша схема й темна тема в тій самій активності, на інших вкладках і після перезапуску;
    - скриншот-тести «Вхід», «Сьогодні», «Тиждень», деталі запису, «Клієнти», «Ще», «Налаштування», «Поділитись» у кожній схемі й режимі (`assertDrawnInEveryScheme`, PNG — у `build/outputs/screenshots`).
  - Перевірка: `./scripts/check-design-tokens.sh && ./gradlew lint test assembleDebug` — зелено (див. 1.4.10).
  - Відхилення: скриншот-тести без еталонних зображень — перевіряють фон схеми й акцентну роль на кожному рендері. Рендер на Mac і Linux-раннері відрізняється згладжуванням шрифтів, тож еталони падали б без причини; за потреби — Roborazzi з еталонами з CI. Фон вікна холодного старту лишився за системою (перший кадр при «Темна» на світлій системі — світлий).
  - Пристрій: встановлення й запуск без збоїв; телефон заблокований, вигляд схем на пристрої **не перевірено**. Android 10 — ні.
  - Не зроблено: ~~віджет — задача 1.4.11~~ — з 1.4.11 віджет бере ту саму схему й режим і перемальовується одразу після зміни (`ScheduleWidgetColorsTest`, `ScheduleWidgetSyncTest`, арх. 10.21); на пристрої вигляд віджета в інших схемах не перевірено. Веб-адмінка — етап 3, ті самі ключі схем.

**1.4.13 Сітка слотів дня («як квитки в кіно»)** · AND · залежить від: 1.4.2, 1.4.4, 1.4.12 · ‖ 1.5.x
- Вимога ТЗ («Екран дня в застосунку майстра — сітка слотів», відгук замовника 2026-12-07): зі списку записів не видно, як пройде день. Головний вигляд «Сьогодні» і дня з «Тижня» — сітка всіх слотів робочого дня.
- Вільні слоти діляться на «відкритий для клієнтів» (саме його зараз пропонує сторінка запису) і «ще не відкритий» з причиною в підписі або за дотиком: притримано ущільненням, менше мінімального часу до запису, за горизонтом запису, онлайн-запис вимкнено. Джерело істини — сервер (той самий розрахунок, що для публічної сторінки); причину сервер віддає полем у вікнах майстра — якщо поля немає, додати. Майстер записує в будь-який вільний слот. У підсумку дня — «відкрито для клієнтів: N».
- Слоти — з кроком запису майстра, від початку до кінця робочого дня. Стани: вільний відкритий, вільний ще не відкритий, зайнятий, перерва, минулий, поза графіком (запис поза графіком показується окремо). Стан видно і кольором, і підписом/іконкою (не лише кольором — доступність), кольори — ролі теми з `:core:designsystem`.
- Запис довший за крок — один блок на кілька слотів з іменем клієнта, послугою й часом; порожні проміжки між записами видно як вільні слоти.
- Над сіткою — підсумок дня: кількість записів, вільний час, найближче вільне вікно, перерви; легенда станів.
- Дотик до вільного слота — новий запис із підставленим часом; до зайнятого — деталі запису; до перерви — графік дня.
- Вихідний і день без графіка — окремий зрозумілий стан. Студія: власник перемикає майстра або бачить колонки майстрів.
- Список записів лишається другим виглядом (перемикач «Сітка / Список», вибір зберігається на пристрої). Офлайн — сітка з кешу календаря.
- Дані: `GET /calendar` (записи, графік, перерви) і вікна майстра з `GET /availability` з `recommended`; якщо для сітки бракує полів — додати їх у відповідь сервера окремим комітом із тестом і оновленням `openapi.json`.
- Віджет (1.4.11): у режимах «Сьогодні» й «Завтра» — компактна смуга слотів дня з тими самими станами.
- Готово, коли:
  - на демо-акаунті день з дев'ятьма записами, перервою й «дірками» читається з одного екрана без прокручування списку: видно зайняті, вільні слоти й перерву;
  - дотики ведуть у правильні екрани з правильним часом; після нового запису (у тому числі з realtime) сітка оновлюється;
  - unit-тести побудови сітки (крок, довгі записи, перерви, запис поза графіком, вихідний, перетин опівночі відсутній) і скриншот-тести в кожній схемі й режимі зелені; контраст станів не нижче WCAG AA.
- Стан (2026-12-07): **серверна частина виконана локально** (окремий локальний коміт у `main` `nails-server`; PR, рев'ю й CI на GitHub — після появи віддаленого репозиторію); **Android-частина: застосунок і смуга у віджеті виконано** (нижче). Що зроблено й де лежить — арх. 7.24 (і 6.8, 17 п. 84–86). Коротко:
  - відхилення від тексту задачі (арх. 7.24): замість полів у `GET /availability` — новий `GET /api/v1/calendar/slots?from&to[&staff][&service&addons[]]` (до 7 днів). Сітка не знає послуги й потрібна по майстрах, а `/availability` вимагає послугу й зливає майстрів; `GET /calendar` кешується в Room на 42 дні, а стан «відкритий» живий і дорогий. `GET /calendar` і `GET /availability` не змінено;
  - відповідь: для кожного майстра (власник — усі активні, майстер студії — себе; чужий — 403) — `online_booking` (`enabled` / `booking_page_unavailable` / `staff_disabled` / `service_not_online`), еталонна послуга `service {id, name, duration_min}` і кожна дата з `slot_step_min` і `slots[] {start, end, offered, not_offered_reason}`; причини — `past`, `online_booking_off`, `beyond_horizon`, `min_lead`, `compaction` (перша за пріоритетом); `as_of` — момент розрахунку;
  - джерело істини — рушій вікон (аудиторія `STAFF` через той самий кеш): причину й крок віддає сам рушій з тих самих фільтрів, що й `recommended`; онлайн-запис — `BookingTargets` з аудиторією `CLIENT` і доступність сторінки запису (правила й текст згоди). Множина відкритих слотів дорівнює вікнам публічного `availability/slots` для того самого майстра й послуги — тест на 9 наборах правил;
  - правило без обраної послуги (арх. 17 п. 84): у кожного майстра — найкоротша послуга з онлайн-записом, яку він виконує (тривалість — як у нього); `service` у запиті задає іншу для всіх;
  - тести: `CalendarSlotsTest` (18), новий випадок `AvailabilityCacheTest`, 7 запитів у `IsolationProbes`; `openapi.json` оновлено; контракт для Android — ще й `nails-android/docs/api-contract-v0.md`, розділ «Сітка слотів дня» (окремий коміт лише документа);
  - перевірка (команди CI в образі `nails-server-ci:local` з робочою копією, змонтованою поверх `/app`, на чистій БД `deploy/compose.ci.yaml`): `composer lint`, `composer analyse` — чисто; Pest Unit + Feature — 1343 зелені (`--parallel`, 8 процесів); Arch — 27; розбіжності `openapi.json` немає; `npm run lint`, `typecheck`, `test` (85), `build` + `size --strict` — зелено; `octane-isolation-e2e` (FrankenPHP з одним воркером, нові запити матриці теж) і `e2e-public` (Playwright, 22) — зелено;
  - лишається Android-частині: сітка «Сьогодні» й дня з «Тижня», віджет, скриншот-тести, перемикач «Сітка / Список»; демо-кабінет має лише 3 записи на день без перерви, тож день із дев'ятьма записами, перервою й «дірками» для критерію треба створити через API майстра (перерва — виняток `add_break`, записи — `POST /appointments`) або окремою зміною `demo:seed`.
- Стан Android-частини (2026-12-07): **застосунок виконано локально** (віджет — окремим комітом, «Стан смуги у віджеті» нижче) (окремий локальний коміт у `main` `nails-android`; PR, рев'ю й CI на GitHub — після появи віддаленого репозиторію; сервер не змінювався — контракту 7.24 вистачило). Що зроблено й де лежить — арх. 10.23. Коротко:
  - компонування: порівняно вертикальну шкалу часу, пропорційні «лінійки» й однакові клітинки; обрано клітинки в 3–8 колонок (на телефоні — 4): кожен момент, з якого клієнт може почати послугу, — плитка з часом, записи (з буферами), перерва й неробочий час — плитки на кілька клітинок; над сіткою — підсумок дня (записів, вільно, відкрито для клієнтів, найближче вільне вікно, перерва), для якої послуги пораховано «відкриті» з «Інша послуга», легенда станів цього дня;
  - стани: відкритий для клієнтів, ще не відкритий із причиною (коротко на плитці, повністю — у підказці й для TalkBack), минув, коротке вікно, вільно (без сервера), зайнято (очікує, триває, минулий, поза графіком), перерва, не працюю — кожен ще й текстом, місця — іконкою; кольори — ролі теми;
  - дотики: вільне місце й коротке вікно — новий запис на цей час і цього майстра (лише онлайн), запис — деталі, перерва й неробочий час — «Графік роботи»;
  - перемикач «Сітка / Список» (вибір на пристрої, типова — сітка), студія (з «Усі» — сітки майстрів одна під одною), офлайн (з кешу без станів), оновлення разом із днем, на `calendar.changed`, після власних змін (за `calendar_version`) і щодесять хвилин;
  - критерії: день демо-акаунта з дев'ятьма записами, перервою й «дірками» (записано з окремого стека сервера через API майстра) — три рядки, з підсумком і легендою на екрані 360 × 640 dp без прокручування (скриншот-тест `today-grid`); дотики й оновлення — `SlotGridPageTest`, `TodayGridViewModelTest`, `RealtimeAppTest`; побудова сітки — `SlotGridTest` (крок, довгі записи, перерви, запис поза графіком, вихідний, опівніч); скриншот-тести в кожній схемі й режимі; контраст станів — `SlotGridLooksTest`;
  - перевірка: `./scripts/check-design-tokens.sh && ./gradlew lint test assembleDebug` — зелено (lint без зауважень; 504 unit-тести, з них 7 пропущені — `LiveServerCheckTest` без адреси сервера); release, як у CI (`./gradlew :app:bundleRelease :app:assembleRelease && ./scripts/check-release-apk.sh`), — зелено; дані для фікстур і скриншотів записано з окремого compose-проєкту сервера на git worktree, після запису його знято з томами;
  - не зроблено: ~~смуга слотів у віджеті (наступна задача)~~ — зроблено, нижче; «Тиждень» лишився колонками; перерва відкриває загальний «Графік роботи», а не день; на телефоні не перевірено — він не був підключений.
  - стан критерію «без прокручування» (2026-12-07, після 1.4.14 і приймання віхи 1.5): підписана кнопка 1.4.14 закривала на 360 × 640 dp записи 16:30 і 17:15 дня з дев'ятьма записами, а «притримано» й «Експрес-манікюр» рвалися посередині слова — **виправлено** окремими комітами в `main` `nails-android` (арх. 10.23, «Виправлення за прийманням»): щільніше над сіткою, над плитками кнопка згортається до «+», слова не рвуться («у резерві», перенос після дефіса); `SlotGridFitTest` (нативна графіка, 360 × 640 dp) перевіряє, що жодна плитка дня з дев'ятьма записами не під кнопкою (і з кнопкою «Інша послуга»), а жоден текст не рветься посередині слова; перевірка `./scripts/check-design-tokens.sh && ./gradlew lint test assembleDebug --rerun-tasks` — зелено (lint без зауважень у 18 звітах; 542 unit-тести, 7 пропущені — `LiveServerCheckTest` без адреси сервера; 242 PNG перезібрано).
- Стан смуги у віджеті (2026-12-07): **виконано локально** (окремий локальний коміт у `main` `nails-android`; сервер не змінювався). Що зроблено й де лежить — арх. 10.23, «Смуга дня у віджеті». Коротко:
  - у «Сьогодні» й «Завтра» над списком віджета — плитки сітки дня (та сама `slotGrid()`, ті самі `TileLook`, кольори й описи для TalkBack — тепер у `:core:ui` `grid/TileLooks.kt`), під ними «Відкрито для клієнтів: N»; дотики — як у сітці (вільне місце — новий запис на цей час для цього майстра через новий `AppLink.Book`); власник студії без розкладу — смуга кожного майстра з іменем;
  - дані лише з кешів: останні відповіді `GET /calendar/slots` для еталонних послуг тепер зберігаються по датах (`CalendarSlotsStore`, DataStore `calendar_slots.json`, стирає `AccountDataCleaner`) — їх пишуть фонова робота віджета (одразу після `GET /calendar` на ті самі 7 днів) і екран дня; стани видно, лише поки відповідь не старша за 60 хв і тієї самої `calendar_version`, що кешований день, інакше — місця «вільно» з підписом «Які вікна відкриті для клієнтів, видно в застосунку»; `ScheduleWidgetSync` перечитує слоти, коли вони відстали від кешованого дня (раз на пару версій);
  - критерії: «та сама сітка з тими самими станами» — `ScheduleWidgetStripStateTest` порівнює смугу з сіткою екрана дня на справжніх відповідях демо-акаунта; дотики й описи — `ScheduleWidgetStripContentTest`; справжній граф (фонова робота → смуга з «Відкрито для клієнтів: 1») — `ScheduleWidgetAppTest`; скриншоти справжнього віджета в кожній схемі й режимі — `ScheduleWidgetScreenshotTest` (день із дев'ятьма записами, перервою й двома «дірками» — два рядки по шість плиток на віджеті 320 dp);
  - перевірка: `./scripts/check-design-tokens.sh && ./gradlew lint test assembleDebug` — зелено (lint без зауважень; 529 unit-тестів, з них 7 пропущені — `LiveServerCheckTest` без адреси сервера);
  - відхилення від арх. (оновлено 10.21, 10.23, 19): відповідь слотів тепер зберігається на пристрої (лише для віджета; екран дня, як і раніше, питає сервер); на телефоні не перевірено (не підключений); на найвужчому віджеті (180 dp) вкладка «Тиждень» не вміщується — вада 1.4.11, лишилась.

**1.4.14 Огляд зручності екранів застосунку** · AND · залежить від: 1.4.2–1.4.5, 1.4.10, 1.4.13 · ‖ 1.5.x
- Відгук замовника (2026-12-07): «інтерфейс загалом не дуже зручний». Пройти всі екрани очима майстра без технічного досвіду й виправити очевидні проблеми зрозумілості: незрозумілі підписи, зайві кроки до частих дій (новий запис, перенесення, дзвінок клієнту, вільні вікна), перевантажені екрани, дрібний текст, неочевидну навігацію, порожні стани без підказки. Візуальний стиль не переробляти (дизайн — окремо, арх. 1.5), нових функцій не додавати; зміни невеликі й очевидно корисні.
- Готово, коли: переглянуто PNG скриншот-тестів усіх ключових екранів; зміни перевірено тестами; список «було → стало» і питання на рішення замовника записано (арх. 10.24, тут).
- Стан (2026-12-07): **виконано локально** (окремий локальний коміт у `main` `nails-android`, після коміту смуги у віджеті 1.4.13). Що змінено — арх. 10.24. Коротко:
  - «Сьогодні»: «+» → «+ Новий запис»; стрілки між днями біля «Сітка | Список» (раніше лише свайп); назви кнопок-іконок на довге натискання;
  - «Офлайн» → «Немає зв’язку» на всіх екранах; причини в сітці без «горизонту» й «ущільнення» («надто скоро», «надто далеко», повний текст — словами «Правил запису»);
  - форма запису: під неактивною «Записати» — чого бракує;
  - «Лендінг» → «Моя сторінка»; «Поділитись»: Viber — номером, посилання — без `?src=link`; «Кредити AI і SMS» → «Кредити на помічника й SMS»;
  - нові скриншот-тести для огляду: новий запис, картка клієнта, «Графік роботи», «Правила запису», «Послуги» (у кожній схемі й режимі);
  - перевірка: `./scripts/check-design-tokens.sh && ./gradlew lint test assembleDebug` — зелено (lint без зауважень; 537 unit-тестів, з них 7 пропущені — `LiveServerCheckTest` без адреси сервера).
- На рішення замовнику (не змінено, бо це вже вибір, а не очевидна вада):
  - «Колір у розкладі» майстра студії вводиться кодом `#2a62b8` — краще готові кольори на вибір, як «Колір акценту» сторінки;
  - верхня панель «Сьогодні» з іконками «Усі записи» й «Поділитись» без підписів: місця на підписи немає; варіанти — перенести «Записи» у «Ще» або в нижню панель;
  - ~~підписана кнопка «Новий запис» на маленькому екрані трохи закриває правий нижній кут сітки (видно після невеликого прокручування) — лишити підпис чи повернути «+»~~ — виправлено 2026-12-07 без вибору замовника: підпис лишився, над сіткою щільніше, а коли плитки все ж ідуть під кнопку, вона згортається до «+» (1.4.13, «стан критерію»);
  - «Тиждень» — лише свайп між тижнями (стрілки не вміщуються в панель поряд із «Цей тиждень»);
  - на найвужчому віджеті вкладка «Тиждень» не вміщується: дозволити мінімальну ширину 4 клітинки або скоротити підписи;
  - список під смугою дня у віджеті повторює записи смуги (час, клієнт) — лишити обидва чи показувати у віджеті лише смугу;
  - у сітці дня підсумок, рядок послуги й легенда займають майже половину екрана до плиток — питання дизайну.

### Віха 1.5 — AI-ядро й облік витрат (сервер)

**Мета віхи:** сервер приймає голосову або текстову команду майстра, розпізнає її, будує план з карткою, виконує його після підтвердження і відкочує. Кожна платна операція врахована в кредитах. STT і LLM обрано за бенчем.

**1.5.1 Облік витрат** · BE · залежить від: 1.2.7 · ‖ 1.3, 1.4
- Таблиці `credit_allowances`, `credit_balances`, `credit_daily_usage`, `credit_ledger` (append-only), `usage_events`; глобальні `ai_models` (з `supported_parameters` і `zdr_endpoints`), `fx_rates`, `provider_prices`, `system_costs`.
- `CostMeter`: перевірка `spent + est ≤ ліміт` під `SELECT … FOR UPDATE` → виклик → факт (арх. 8.9). Резервів і sweeper у MVP немає («На потім»).
- Команди `credits:set-allowance|grant|report|rollover`, `fx:sync-nbu`, `openrouter:sync-models`.
- `GET /usage`; сповіщення на 20/5/0% майстру і 80/95/100% власнику (поки в лог і пошту; Telegram після 1.7.3).
- **Звіт про витрати майстру** (припущення ТЗ): `reports:usage-staff` щопонеділка й 1 числа о 09:00 → push `usage.report` і запис у стрічці сповіщень: залишок кредитів і частки AI та SMS лише у відсотках, без сум (арх. 9.5).
- Готово, коли:
  - паралельні виклики перевищують ліміт щонайбільше на суму `est` викликів у польоті (тест із кількома з'єднаннями);
  - повтор із тим самим `external_id` не списує двічі;
  - rollover 1 числа дає `expiry` + `grant`;
  - звіт майстру приходить за розкладом і не містить сум у гривнях чи доларах (тест на фікстурі з AI і SMS).
- Стан (2026-12-06): **виконано локально** (локальний коміт у `main` `nails-server`; PR, рев'ю й CI на GitHub — після появи віддаленого репозиторію). Ключа OpenRouter ще немає (Z5): облік перевірено тестами на штучних фактах. Що зроблено й де лежить — арх. 8.11. Коротко:
  - схема: тенантні `credit_allowances` (історія, append-only), `credit_balances` (+ пороги надісланих сповіщень), `credit_daily_usage`, `usage_events`, `credit_ledger` (append-only), `staff_notifications` (стрічка майстра, раніше за 1.4.6); глобальні `ai_models`, `fx_rates`, `provider_prices`, `system_costs`; функції `tenants_for_period_rollover()` і `tenants_for_usage_report()`;
  - `Billing\Contracts\CostMeter` (`check` під `FOR UPDATE` балансу → виклик → `record`; `meter`, `finalize`, `refund`, `runBudget`), `CostEstimator`, `ModelCatalog`, `CreditUsage`; лінивий перехід періоду;
  - команди: оператора `credits:set-allowance`, `credits:grant`, `credits:report`; планувальника `credits:rollover` (00:05), `openrouter:sync-models` (04:00), `reports:usage-staff` (09:00, звіт — пн і 1 числа), `fx:sync-nbu` (16:30), усе за Києвом; типовий ліміт у `tenant:create` і `demo:seed`;
  - `GET /api/v1/usage` → `{remaining_percent, state, period_ends_on, ai_daily_limit_reached}`;
  - сповіщення: майстру (власниці) — `credits.low` на 20/5/0 % і денний ліміт AI (стрічка + push через `StaffPush`, до FCM — лише журнал), власнику системи — 80/95/100 % і денний ліміт (журнал і пошта на `OPS_ALERT_EMAIL`); звіт `usage.report` лише у відсотках;
  - тести критеріїв: `CostMeterRaceTest` (6 процесів: перевищення місячного обсягу й денного ліміту ≤ (воркери − 1) × est), `CostMeterTest` (повтор `external_id` не списує двічі), `CreditPeriodTest` (rollover 1 числа: `expiry` + `grant`, ідемпотентно; розклад), `UsageReportTest` (розклад, фікстура з LLM, STT і SMS у гривнях, у тексті лише відсотки); ще `CreditAlertsTest`, `CatalogSyncTest`, `UsageTest`, `CreditsCommandsTest`;
  - перевірено в dev: живий каталог OpenRouter (496 моделей) і курс НБУ, `GET /usage` демо-кабінету, тижневий звіт і сповіщення про денний ліміт у стрічці;
  - відхилення від архітектури (оновлено в арх. 3.2, 4.1, 4.9, 4.10, 5.3, 5.5, 7.4, 8.2, 8.9, 8.11, 9.3, 9.5, 14.7, 17 п. 77–83, 19): відкритий каталог OpenRouter читає Billing (`OpenRouterCatalog`), а не AdminClient 1.5.2, без `/models/{id}/endpoints`; `system_costs.cost_micros` замість `credits`; ключі журналу `usage|adjust|refund:{provider}:{external_id}`; Laravel Notifications не використано (Action `NotifyTenantOwners` + `StaffPush`); `staff_notifications` створено тут, а не в 1.4.6;
  - виправлення після приймання (2026-12-07, арх. 8.11, рішення 17 п. 81): відмова перевірки з залишком понад 5 % (місячного обсягу чи денного ліміту AI) — завелика оцінка, а не вичерпання: сповіщень немає, пороги лишаються фактичними; у критичній зоні — «вичерпано», і `GET /usage` показує те саме (0 %, `exhausted` до поповнення чи нового періоду; `ai_daily_limit_reached = true` після сповіщення про денний ліміт); списання не знижує позначку «вичерпано» й не повторює сповіщення (`CreditAlertsTest`, `UsageTest`, сценарії приймання $7.90 з $10 і $2.90 з $3);
  - не зроблено в межах задачі: справжні виклики через `CostMeter`, `BudgetMiddleware`, `CostRecorder`, `ai:reconcile-costs`, `openrouter:sync-key-usage` (1.5.2); щоденний звіт власнику `reports:daily-cost` і Telegram-бот власника (1.7.3); FCM і API стрічки (1.4.6); тарифи TurboSMS (2.2.3); пошту на справжній SMTP не перевірено — транспорт від замовника (Z12).

**1.5.2 Шлюз OpenRouter** · AI · залежить від: 1.1.S2, 1.5.1
- Інтерфейси `AgentGateway` і `SttGateway`; `laravel/ai` 1.5.0 за ними.
- Provider options: ZDR, `data_collection: deny`, `require_parameters`, `models[]`, `max_price`, `user` = HMAC тенанта.
- `RequestParams`: роль надсилає лише ті параметри, які підтримує хоча б один ZDR-ендпоінт кожної моделі ланцюжка; `#[Temperature]` і `temperature` не використовуємо (арх. 8.2, 8.4).
- `ai:check-model-params`: у CI на знімку каталогу, на старті й після `openrouter:sync-models` на живому каталозі (алерт власнику); тест правила «сімейства охоронця й клієнтського агента не перетинаються» (арх. 8.4).
- `AdminClient` (`/generation`, `/models`, `/models/{id}/endpoints`, `/endpoints/zdr`, `/audio/transcriptions/models`, `/key`, Management API `/keys`).
- Ключі OpenRouter `prod`, `nonprod`, `bench` з окремими лімітами; `openrouter:sync-key-usage` переносить витрати `nonprod` і `bench` у `system_costs` (арх. 8.2).
- Повтори й таймаути (арх. 8.2), middleware `BudgetMiddleware` і `CostRecorder`, `ai_payloads` з TTL, `ai_settings`. Supervisor-и Horizon уже є з 1.1.1; тут перевіряються таймаути й спроби AI-черг (арх. 9.4).
- Від 1.5.1 (арх. 8.11): кожен платний виклик — `Billing\Contracts\CostMeter::meter($tenantId, new UsageCharge(kind, purpose, est), fn () => new MeteredCall($value, [UsageRecord…]))` поза транзакцією (задача ходу — `#[ManualTenantTransactions]`); оцінка — `CostEstimator::llm($models, $promptTokens, $maxTokens)` / `stt($model, $durationMs)`; відмови — `InsufficientCredits` (402 `credits_exhausted`), `DailyAiLimitExceeded` (429 `ai_daily_limit`; `clientAgentShare` → `template_only`); бюджет ходу — `CostMeter::runBudget($tenantId, RunBudget::MasterTurn)`; без `usage.cost` — `UsageRecord(costStatus: Estimated)`, а факт з `/generation` — `CostMeter::finalize()`. Каталог (ціни, `supported_parameters` моделі й кожного ZDR-ендпоінта) уже в `ai_models` (`openrouter:sync-models`, щодня 04:00) — RequestParams і `ai:check-model-params` читають його через `Billing\Contracts\ModelCatalog`; AdminClient лишаються запити з ключем. Витрати ключів nonprod/bench — `Billing\Actions\RecordSystemCost` (`SystemCostKind::Nonprod|SttBench`, `source_id` — дата й ключ).
- Готово, коли:
  - з fake-провайдером працюють повтори, fallback моделі й зупинка за бюджетом;
  - на staging реальний виклик записує `usage_events` з фактичною вартістю;
  - `ai:check-model-params` падає, якщо модель ролі чи її fallback не має ZDR-ендпоінта з усіма надсиланими параметрами; жоден запит не містить `temperature` для моделі без його підтримки;
  - ліміти всіх трьох ключів виставлено через Management API; ліміт `prod` рахується лише від денних лімітів тенантів, а витрати `nonprod` і `bench` з'являються в `system_costs` і щоденному звіті.
- Стан (2026-12-07): **виконано локально, крім усього, що потребує ключа OpenRouter (Z5)** (локальний коміт у `main` `nails-server`; PR, рев'ю й CI на GitHub — після появи віддаленого репозиторію). Що зроблено й де лежить — арх. 8.12; спайк 1.1.S2 без ключа — `nails-server/docs/spike-1.1.S2.md`. Коротко:
  - `laravel/ai` 1.5.0 (тягне `symfony/yaml` 8.2.0) за контрактами `Ai\Contracts\{AgentGateway, SttGateway, AgentTool}`; SDK поза модулем Ai заборонено arch-тестом; драйвери SDK `nails-openrouter` (без власних повторів SDK, таймаут з'єднання 5 с) і `nails-stub` — детермінована заглушка для dev без ключа (`AI_DRIVER=stub` у `dev.env`, лише local/testing; сценарії — `resources/ai/stub-scenarios.json`, облік — за цінами знімка каталогу);
  - кожен запит: `models[]` ролі, `provider {zdr, data_collection: deny, require_parameters, allow_fallbacks, max_price}`, `user` — HMAC тенанта, `session_id` — хід; `RequestParams` — обов'язкові параметри ролі, `max_tokens` чи `max_completion_tokens`, бажані `reasoning`/`seed` лише за підтримки всього ланцюжка; ендпоінти з Safety Retention не рахуються (акаунт «лише ZDR»); `temperature`/`top_p` заборонені в конфігу;
  - кожен крок LLM і кожна спроба STT — `CostMeter::meter()` (оцінка `CostEstimator`, факт з `usage.cost`/`X-Generation-Id`, без нього — оцінка й `FinalizeGenerationCost` з `/generation`); `BudgetMiddleware` (бюджет і межа часу ходу), `MeteredStep` (облік, один повтор на з'єднання/5xx/429 з паузою 0,5–1,5 с, `ai_payloads` з TTL 30 днів), 402 → алерт власнику; STT Scribe v2 → Nova-3 з параметрами кожної моделі за каталогом;
  - `ai:check-model-params` (CI — крок `AI model params` джоба `quality` на знімку `resources/ai/catalog-snapshot.json`; старт `scheduler` і 04:10 — живий каталог з алертом; перевизначення тенантів; сімейства охоронця й клієнтського агента), `ai:catalog-snapshot`, `AdminClient` (`/generation`, `/key`, `/keys`, `/keys/{hash}`), `openrouter:set-key-limits` (00:15; prod = 1,5 × денні ліміти AI активних тенантів), `openrouter:sync-key-usage` (09:00 → `system_costs`), `ai:reconcile-costs` (03:00), `ai:prune-payloads` (00:20), `ai:smoke` (справжній виклик для перевірки з ключем); таблиці `ai_settings`, `ai_payloads`, `ai_key_usage_snapshots`, 5 SECURITY DEFINER-функцій; таймаути AI-черг звіряє `AiTimeoutsTest`;
  - тести (фейковий HTTP-транспорт з відповідями за документацією OpenRouter): повтори, fallback моделі (`model` відповіді → `usage_events.model`), зупинка за бюджетом і часом, жоден запит без `temperature`, `ai:check-model-params` падає без ZDR-ендпоінта з усіма параметрами;
  - **відхилення:** ланцюжки моделей арх. 8.4 змінено (з «лише ZDR» у Luna/Terra лишається лише Azure без `max_tokens`, а в Gemini — жодного ендпоінта): запасна агентів — `mistralai/mistral-large-4-0`, запасна охоронця — `google/gemma-4-31b-it`; перемикання STT Scribe → Nova зроблено вже тут; звірка не приписує тенанту витрату без `usage_events` (лише алерт);
  - **не виконано (немає ключа, Z5):** «на staging реальний виклик записує `usage_events` з фактичною вартістю» — шлях є (`ai:smoke <slug>`), але живого запиту не було (staging теж немає); ліміти ключів не виставлено в реальному акаунті (`openrouter:set-key-limits` без Management-ключа лише попереджає); витрати `nonprod`/`bench` не з'являлися в `system_costs` наживо; щоденного звіту власнику ще немає (`reports:daily-cost` — 1.7.3); CI-підмножина evals (загальний критерій 9) — немає агентів і ключа `nonprod`.

**1.5.3 Розпізнавання мовлення** · AI · залежить від: 1.5.2, 1.2.6
- `SttGateway`: Scribe v2 → Nova-3 з перемиканням за таймаутом, 5xx/429 або порожнім текстом; `language: "uk"`; `keyterms`.
- `VocabularyBuilder` (клієнти за 12 місяців, `name_variants`, `client_aliases`, послуги й аліаси, доменний список ≈ 60 термінів) з кешем і скиданням за подіями; `GET /agent/vocabulary`.
- `voice_inputs`, приватне сховище аудіо, `retention_until`.
- Від 1.5.2 (арх. 8.3, 8.12): `Ai\Contracts\SttGateway::transcribe(new SttRequest($tenantId, $audio, 'audio/mp4', $durationMs, $keyterms, $turnId))` уже перемикає Scribe v2 → Nova-3 (таймаут, з'єднання, 5xx, 429, відмова, порожній текст), обрізає keyterms (≤ 500 по ≤ 50 символів, Nova — 100), шле кожній моделі лише параметри її ZDR-ендпоінтів і обліковує кожну спробу через `CostMeter`; `Transcript` має слова, модель, `fallbackUsed`, `usageEventId`, спроби. Тут лишаються `VocabularyBuilder`, `voice_inputs`, сховище аудіо й приймання на фразах; без ключа — `AI_DRIVER=stub` (стенограма — `AI_STUB_TRANSCRIPT`).
- Готово, коли:
  - на 5 фразах ТЗ (записаних командою) текст і сутності розпізнаються;
  - fallback спрацьовує на імітованому таймауті;
  - словник ≤ 500 термінів по ≤ 50 символів.
- Стан (2026-12-07): **виконано локально, крім приймання на фразах — немає ключа OpenRouter (Z5) і записів (Z6)** (локальний коміт у `main` `nails-server`; PR, рев'ю й CI на GitHub — після появи віддаленого репозиторію). Що зроблено й де лежить — арх. 8.13; формат набору й запуск бенчу — `nails-server/docs/stt-bench.md`. Коротко:
  - `VocabularyBuilder` на тенант і видимість учасника (майстер студії — свої клієнти): розмовні назви → імена клієнтів за близькістю записів (12 місяців / майбутні / створені за 12 місяців, до 300) → послуги з назвами й синонімами → доменний список (`resources/ai/stt-domain-terms.json`, 63 терміни з суржиком) → розмовні форми імен → прізвища; ≤ 500 по ≤ 50; кеш redis-cache, скидання за `ClientsChanged`, `ServicesChanged`, `AppointmentChanged`; `GET /api/v1/agent/vocabulary` (OpenAPI, матриця ізоляції);
  - `voice_inputs` (RLS, `TenantFixture`, CHECK ↔ enum, без `DELETE`), диск `voice`, `StoreVoiceInput` (≤ 2 MB, ≤ 60 с, тривалість із M4A/WAV), `RecordDeviceTranscript`, `VoiceRecognition` (словник → `SttGateway` → результат чи відмова в `voice_inputs`) для `RunMasterTurn` 1.5.5, `ai:prune-voice-audio` (00:25, `voice_audio_due()`); запит STT виділено в `SttTranscriber` (той самий для бенчу);
  - dev без ключа: `ai:stub-transcript` (довільний текст або п'ять фраз ТЗ `--phrase=…`);
  - тести критеріїв: fallback Scribe → Nova на імітованому таймауті (`VoiceInputsTest`, `SttGatewayTest`), словник ≤ 500 по ≤ 50 (`VocabularyTest`, `VoiceSupportTest`); ще порядок і видимість словника, кеш і скидання, збереження й відкат аудіо, відмови, retention, метрики бенчу;
  - **для 1.5.4 підготовлено** інструмент `ai:stt-bench` (набір у `storage/app/private/stt-bench`, `--init`, `--dry-run`, `--tenant`, `--stub`, стеля `--max-usd`, звіти JSON/Markdown) і приклад набору п'яти фраз ТЗ (`resources/ai/stt-bench/tz-phrases.jsonl`);
  - **відхилення** (арх. 8.13): словник — на видимість учасника, скидання й за `AppointmentChanged`, бенч — без `CostMeter` (витрати ключа `bench` → `system_costs`), набір — у приватному сховищі сервера;
  - **не виконано:** «на 5 фразах ТЗ (записаних командою) текст і сутності розпізнаються» — немає ключа `bench`/`nonprod` (Z5) і записів (перевірка — команда в `docs/stt-bench.md`, розділ «Приймання 1.5.3»); якість на суржику, `words`/`confidence` і ліміт keyterms Nova-3 через OpenRouter не перевірено; ~~`client:erase` не чистить `voice_inputs.text` (до 2.5)~~ — чистить з 2026-12-07 (приймання віхи 1.5, нижче); ціна MAI-Transcribe у каталозі схожа на $/год (арх. 19) — звірити до вибору моделі в 1.5.4.

**1.5.4 Бенч STT і вибір моделі — точка рішення** · AI · залежить від: 1.5.3, фрази майстра (Z6)
- `php artisan ai:stt-bench`: Scribe v2, Nova-3, Voxtral Small Transcribe 3, MAI-Transcribe 2.5 × keyterms (0/100/500) × з `language` і без.
- Метрики: помилки сутностей (основна), WER/CER, p50/p95, вартість.
- Розмітка фраз замовника: еталон і сутності.
- Готово, коли основну й запасну модель (різних вендорів) обрано за даними, рішення записано в арх. 8.3, а конфігурацію оновлено.
- Стан (2026-12-07): **не розпочато — чекає ключа `bench` (Z5) і фраз майстра (Z6)**. Інструмент і формат розмітки готові з 1.5.3 (арх. 8.13, `nails-server/docs/stt-bench.md`): замовник кладе записи й `phrases.jsonl` у `storage/app/private/stt-bench/` і запускає `php artisan ai:stt-bench` (спершу `--dry-run`). Перед рішенням звірити одиницю ціни MAI-Transcribe у каталозі (арх. 19).

**1.5.5 Агент майстра: хід, контекст, інструменти читання** · AI · залежить від: 1.5.2, 1.2.4–1.2.6, 1.2.9, 1.2.11 (або обраний запасний канал подій)
- Від 1.2.11 (арх. 7.7): події `turn.*` — задача `PublishRealtimeUpdate` з `RealtimeUpdate([$topics->user($tenantId, $userId)], 'turn.status', [...])` (`$topics` — `RealtimeTopics`) після коміту (або `RealtimePublisher::publish()` прямо з задачі ходу); топік користувача вже є в токені підписника. Supervisor `ai-master` опитує порожню чергу раз на 3 с — для затримки ходу варто поставити `sleep: 1`, як у `fast`.
- Від 1.2.6 і 1.2.9 (арх. 7.20, 7.21): основа `find_clients` — `Clients\Support\ClientViews::search()` (нормалізація, `name_variants`, розмовні назви, описки, цифри) зі скоупом `VisibleToActor`; запам'ятати вибір майстра — `Clients\Actions\RememberClientAlias`; `master_ref` → `Member::staffFor()`; права інструментів — ті самі Policies модулів. Лишаються ваги давності й частоти, `had_visits`, `service_hint`, транслітерація латиниці.
- Від 1.2.10 (арх. 7.22): основа `get_stats` — `Reporting\Contracts\Statistics::summary($tenantId, LocalDateRange, $staffId)`: `period` інструмента перевести в `LocalDateRange`, майстра — через `Member::staffFor()`/`staffScope()` (як `StatsPolicy`), `metric` — вибрати з того самого підсумку.
- Від 1.5.2 (арх. 8.12): хід — `Ai\Contracts\AgentGateway::run(new AgentRequest($tenantId, AiRole::MasterAgent, $instructions, $text, $history, $tools, turnId: $turnId, timeoutSeconds: $залишок))` поза транзакцією (задача — `#[ManualTenantTransactions]`); інструменти — класи `Ai\Contracts\AgentTool`; `AgentResult` дає кроки для `agent_steps` (модель, провайдер, id генерації, `usage_event_id`, виклики) і `StopReason` (`budget` → «Команда вийшла задовгою», `timeout`, `max_steps` → ескалація `AiRole::MasterAgentEscalation`). Відмови: `InsufficientCredits`, `DailyAiLimitExceeded`, `AiUnavailable` (`reason`), `ModelChainUnavailable`. `timeoutSeconds` = 45 с мінус час STT: 45 + 2 × 15 с не вміщаються в `timeout` 70 с `ai-master`. Без ключа — `AI_DRIVER=stub`: до сценаріїв `resources/ai/stub-scenarios.json` додати п'ять фраз ТЗ з інструментами цієї задачі, щоб Android проходив їх у dev.
- Від 1.5.3 (арх. 8.13): аудіо з `POST /agent/turns` — `Ai\Actions\StoreVoiceInput` у транзакції запиту (`NewVoiceInput($tenantId, $bytes, $mime, $clientDurationMs, $turnId)`; `VoiceInputRejected` з `reason` → 422), текст пристрою — `RecordDeviceTranscript`; у `RunMasterTurn` поза транзакцією — `Ai\Support\VoiceRecognition::transcribe($member, $voiceInputId)` (словник учасника вже як keyterms; результат чи відмова вже в `voice_inputs`; `SttFailed` → `turn.failed {code: stt_failed}`, `InsufficientCredits`/`DailyAiLimitExceeded` — як для LLM); `timeoutSeconds` агента = 45 − час виклику `transcribe()` (міряти навколо нього: `voice_inputs.latency_ms` — лише вдала спроба, без невдалої першої моделі). Додати FK `voice_inputs.turn_id → agent_turns` (складений) і `corrected_text` при «Виправити»; у dev фразу задає `ai:stub-transcript --phrase=…`.
- Таблиці `agent_sessions`, `agent_turns`, `agent_steps`, `agent_refs`.
- `POST /agent/turns` (202, `client_turn_id`, multipart ≤ 2 MB), `GET /agent/turns/{id}`, `/cancel`; задача `RunMasterTurn` у `ai-master`.
- Одночасність: один активний хід на користувача.
- Промпти в `resources/prompts` (статична частина з кешуванням; динамічна: `now`, календар на 14 днів, розклад на 7 днів, контекст екрана, сесія 10 хв).
- Інструменти читання (арх. 8.5.3), `ToolRefGuard`, `RelativeDateResolver`, `ClientMatcher` (нормалізація, варіанти, ранжування, `service_hint`).
- Події `turn.*` через `RealtimePublisher`; FCM `agent.plan_ready`, коли застосунок у фоні.
- Готово, коли:
  - сценарій 2 ТЗ («який доступний час… післязавтра після обіду») повертає `turn.answer` з правильними слотами;
  - вигаданий `ref` відхиляється;
  - чужий тенант недосяжний (тест);
  - тести `RelativeDateResolver` на DST і зміну року зелені.
- Стан (2026-12-07): **виконано локально, крім усього, що потребує ключа OpenRouter (Z5)** (локальний коміт у `main` `nails-server`; PR, рев'ю й CI на GitHub — після появи віддаленого репозиторію). Що зроблено й де лежить — арх. 8.14. Коротко:
  - таблиці `agent_sessions`, `agent_turns` (+ `answer`, частковий UNIQUE «один активний хід на користувача»), `agent_steps`, `agent_refs` (RLS, `TenantFixture`, CHECK ↔ enum, без `DELETE`); складений FK `voice_inputs.turn_id → agent_turns`;
  - `POST /api/v1/agent/turns` (`tenant.manual`, 20/хв; голос multipart ≤ 2 MB через `StoreVoiceInput` / текст пристрою / текст; той самий `client_turn_id` — той самий хід; чужий запис, клієнт чи майстер контексту — 422; кредити — 402 `credits_exhausted`, денний ліміт — 429 `ai_daily_limit`; нова команда скасовує активну; сесія 10 хв; «Виправити» — `voice_inputs.corrected_text`), `GET /agent/turns/{id}`, `POST /agent/turns/{id}/cancel` (лише свій хід); OpenAPI, матриця ізоляції;
  - задача `RunMasterTurn` (`ai-master`, одна спроба, 70 с; supervisor `ai-master` — `sleep: 1`): `VoiceRecognition` → `AgentGateway` з інструментами, межа часу 45 с мінус розпізнавання, скасування перед кожним кроком, ескалація на `master_agent_escalation` при вичерпаних кроках зі спільним бюджетом ходу; кроки — `agent_steps`; події `turn.accepted|transcript|status|answer|message|completed|failed` прямо із задачі в топік користувача (`TurnEvents`);
  - промпт (`resources/prompts/master/system.md` + динамічна частина: «зараз», календар 14 днів, розклад 7 днів, дата за замовчуванням, екран, 3 обміни сесії); 10 інструментів читання (`get_day`, `get_schedule`, `find_free_slots`, `check_slot`, `find_clients`, `get_client`, `get_appointments`, `get_services`, `get_booking_rules`, `get_stats`), `ToolRefGuard`, `RelativeDateResolver`, `ClientMatcher` модуля Clients (форми імені, розмовні назви, транслітерація, ваги 0,6/0,25/0,15, `had_visits`, `service_hint`); картка відповіді `card_schema: 1` з даних інструментів (`slot_chips` для швидкого запису);
  - dev без ключа: правила п'яти фраз ТЗ у `resources/ai/stub-scenarios.json` (підстановки дат, ref каталогу й результатів), `ai:master-turn {slug} --phrase=…` — хід з консолі з кроками й карткою;
  - тести критеріїв: сценарій 2 → `turn.answer` зі слотами, рівними `GET /availability` після 14:00 (`MasterTurnTest`), вигаданий ref і ref іншої сесії → `unknown_ref`, чужий тенант недосяжний (`MasterTurnTest` + матриця `ApiIsolationTest`/`OctaneIsolation`), `RelativeDateResolverTest` (2027-03-28, 2027-10-31, 2026 → 2027); ще `MasterToolsTest`, `MasterStubScenariosTest`, `AgentSupportTest`;
  - **відхилення** (арх. 8.14): відповідь `POST` — ресурс ходу, а не `{turn_id}`; події ходу — із задачі, а не `PublishRealtimeUpdate`; `turn.accepted` — коли задача взяла хід; `master_ref` майстра студії — явна помилка; каталог у промпті без перевизначень майстрів; нова команда поки скасовує будь-який активний хід;
  - **не виконано:** жодного справжнього ходу моделі (Z5) — якість викликів інструментів українською й суржиком, кешування промпту, вартість і затримка не перевірені (з ключем: `php artisan ai:master-turn <slug> --phrase=free_slots` та інші фрази); FCM `agent.plan_ready` (немає планів 1.5.6 і FCM 1.4.6); `get_recent_actions` — 1.5.6; видалення ходів за строком (180 днів; строки визначено в арх. 9.6, видалення — 1.7.4); ~~`client:erase` не чистить `agent_turns`/`agent_steps` (разом з `ai_payloads` і `voice_inputs.text` до 2.5)~~ — чистить з 2026-12-07; CI-підмножина evals (загальний критерій 9) — 1.5.7.

**1.5.6 ActionPlan: пропозиції, картка, виконання, відкат** · AI/BE · залежить від: 1.5.5, 1.2.5
- `action_plans`, `action_items`, `ai_feedback`.
- Інструменти `propose_*`, `draft_broadcast`, `remove_plan_item`, `ask_clarification` з пробним прогоном Actions у режимі `dryRun`.
- `CardRenderer` (`card_schema: 1`, усі блоки з `fallback_text`).
- `PATCH /agent/plans/{id}/items/{seq}`; `confirm` з `preconditions_hash`, групами в savepoint-ах і 409 зі свіжою карткою; `PlanExecutor` через ті самі Actions. Перед повторною перевіркою `PlanExecutor` бере advisory-lock зачеплених майстрів і дат у порядку арх. 6.5 (для змін розкладу — ексклюзивні) і рахує доступність без кешу.
- **Розсилка на етапі 1 outbox не пише.** Каналів ще немає, тож `send_broadcast` після підтвердження дає картку з персоналізованим текстом і `contact_action` для кожного отримувача: «Надіслати SMS зі свого телефона» (`ACTION_SENDTO` `smsto:` з `sms_body`), «Поділитися», «Скопіювати текст», «Зателефонувати» (арх. 8.5.4, 8.5.7). Таблиця `outbound_messages`, диспетчер і `POST /outbound-messages/{id}/cancel` з'являються в 2.1.2, як і сказано в 1.2.5.
- Відкат: `POST /agent/plans/{id}/undo` (≤ 24 год, лише останній план) і `propose_undo_last`; `inverse` в `action_log`; скасування відкочується через `RestoreAppointment` (арх. 4.6); `undo_conflict`.
- Від 1.2.5 (арх. 7.19): Actions записів приймають `Connection` викликача, `AppointmentActor` (для агента — `ActorKind::MasterAgent`, `staff_id`, `user_id`) і очікувану `version` (розбіжність — `VersionConflict` → `plan_stale`); `RestoreAppointment` вимагає id рядка `action_log` скасування (`CancelAppointment` з причиною `undo` для відкату створення) і кидає `RestoreRejected` з причиною (`expired`, `changed`, `slot_taken`, `not_a_cancellation`) → `undo_conflict`. Режиму `dryRun` в Actions немає — додати тут. `CreateStaffAppointment` бере джерело параметром (`staff_voice` для агента).
- Ескалація на сильнішу модель за умовами арх. 8.4.
- Від 1.5.5 (арх. 8.14): інструменти — класи `Ai\Agent\Tools\MasterTool` (додати в `MasterToolset::TOOLS`; ref — `ToolRefGuard` через `$this->resolve()`/`$this->ref()`, помилки — `ToolError`, статус — `statusText()`); хід — `Ai\Agent\MasterTurn` (тут додати `turn.plan`/`turn.clarification` і `plan_id` ходу, а `AnswerCard` лишити для інформаційних відповідей); ескалація вже є за `StopReason::MaxSteps` — додати умову «два невалідні `propose_*` поспіль»; «нова команда скасовує попередню» в `StartMasterTurn` зараз скасовує будь-який активний хід — обмежити ходами без плану; `get_recent_actions` і `RememberClientAlias` (вибір клієнтки в картці) — тут; правила заглушки п'яти фраз (`resources/ai/stub-scenarios.json`) доповнити кроками `propose_*`. Статична частина промпту (`resources/prompts/master/system.md`, правило 2) уже описує `propose_*`.
- Готово, коли:
  - сценарії 1, 3, 4 ТЗ дають картки з арх. 8.5.7; у сценарії 1 кожен увімкнений день — окремий виняток;
  - сценарій 5 дає картку етапу 1 (арх. 8.5.7, сценарій 5): скасування, вихідний і для кожної клієнтки ручні дії з персоналізованим текстом; жодного рядка outbox не створено (тест);
  - жодна зміна не відбувається без `confirm` (інваріантний тест);
  - паралельний запис клієнта між показом і підтвердженням дає 409; паралельний запис на дату, яку план закриває, дає оновлену картку, а не тихий запис;
  - відкат створення й скасування працює (скасування → `RestoreAppointment` у попередній статус), а при конфлікті відмовляє з поясненням.
- Стан (2026-12-07): **виконано локально, крім усього, що потребує ключа OpenRouter (Z5)** (локальний коміт у `main` `nails-server`; PR, рев'ю й CI на GitHub — після появи віддаленого репозиторію). Що зроблено й де лежить — арх. 8.15. Коротко:
  - таблиці `action_plans`, `action_items`, `ai_feedback` і поля плану в `action_log` (`plan_id`, `item_id`, `inverse`, `reversible`, `undoes_log_id` — заповнює `Platform\Audit\ActionLogScope` під час вставки); FK `agent_turns.plan_id`, `agent_sessions.open_plan_id`; `agent_turns.clarification`;
  - 14 інструментів пропозицій (`propose_*`, `draft_broadcast`, `remove_plan_item`, `ask_clarification`) і `get_recent_actions`; чернетка плану ходу `PlanDraft`; пробний прогін тими самими Actions у точці збереження, яку відкочують (`PlanRunner`); ескалація за двома невалідними `propose_*` поспіль (`StopReason::Escalate`); уточнення відкритого плану сесії новою командою;
  - `CardRenderer` (`card_schema: 1`, `kind: plan`, усі блоки з `fallback_text`); події `turn.plan`, `turn.clarification`, `plan.updated`, `plan.executed`;
  - `GET /agent/plans/{id}`, `PATCH /agent/plans/{id}/items/{seq}` (`If-Match`, `select|toggle|edit|exclude`), `POST …/confirm` (Idempotency-Key, `TenantLocks::forPlan()` до повторної перевірки, `preconditions_hash`, групи в точках збереження, 409 `plan_stale` з новою версією плану, збереженою після відкату запиту), `…/reject`, `…/undo`; OpenAPI, матриця ізоляції;
  - відкат: `inverse` в `action_log`, план `origin = undo` (snackbar — одразу, голос — `propose_undo_last` з карткою), `RestoreAppointment` для скасувань, `DeleteScheduleException` з версією для винятків; `undo_conflict` з поясненням;
  - розсилка етапу 1 — ручні дії `contact_action` з персоналізованим текстом для кожної клієнтки, outbox не пишеться;
  - dev без ключа: правила п'яти фраз ТЗ доповнено пропозиціями, фраза `undo`; `ai:master-turn … --confirm`;
  - тести критеріїв: `ActionPlanTest` (сценарії 1, 3, 4, 5 → картки 8.5.7, кожен увімкнений день — окремий виняток, сценарій 5 без жодного рядка outbox; інваріант «без confirm нічого не змінюється»; 409 після запису клієнта між карткою й підтвердженням і оновлена картка після запису на закритий день; відкат створення й скасування, конфлікти з поясненням), `PlanRaceTest` (окремі процеси: вихідний проти клієнтського запису — виграє одне), `PlanToolsTest` (ескалація, уточнення, помилки пропозицій);
  - **відхилення** (арх. 8.15): статус `discarded` і `removed` у пунктів; `plan_item_id` у записах і винятках не додано (зв'язок — `action_log.item_id`); PATCH застарілої версії — 409 `plan_stale`; `POST /agent/feedback` немає (відгуки пишуться самі); `plan.executed {plan_id, card}`; режиму `dryRun` в Actions немає (точка збереження з відкатом); тижневий шаблон на етапі 1 не відкочується; тексти картки без відмінювання імен; план `origin = manual` (тап на чип) не зроблено;
  - **не виконано:** жодної справжньої моделі (Z5) — чи складає модель плани з пропозицій на п'яти фразах і суржику, вартість і затримка з 25 інструментами (з ключем: `php artisan ai:master-turn <slug> --phrase=schedule --confirm` та інші фрази, далі evals 1.5.7); FCM `agent.plan_ready` (немає FCM 1.4.6); ~~`GET /action-log` для 1.6.6~~ — зроблено 2026-12-07 (серверна частина 1.6.6, арх. 8.18); ~~`client:erase` не чистить плани й відгуки (імена, телефони в картці) — разом з іншими AI-таблицями до 2.5; строк зберігання планів~~ — чистить з 2026-12-07, строк планів — 1 рік, як `action_log` (арх. 9.6), видалення — 1.7.4.

**1.5.7 Оцінювання агента майстра** · AI · залежить від: 1.5.5, 1.5.6 (датасет можна готувати паралельно з 1.5.5–1.5.6)
- `evals/datasets` з ≥ 150 кейсами (суржик, неоднозначності, DST, кілька намірів, `no_action`).
- Фікстури `solo_basic`, `studio`; `/internal/ai-eval/run` лише в середовищі `eval`; конфігурація promptfoo 0.127.0.
- CI-підмножина ~50 кейсів, нічний прогін × 3 на staging; матриця Haiku 5.5 / GPT-6 Luna / GPT-6.1 Terra. Усе на ключі `nonprod`.
- Бюджет нічного прогону `ai.evals.nightly_budget_usd` із жорсткою зупинкою: `/internal/ai-eval/run` підсумовує `usage.cost` і після перевищення відповідає 429 (арх. 8.2). Показник стабільності кейсу за 3 повторами (арх. 8.4).
- Від 1.5.6 (арх. 8.15): план ходу — `action_plans`/`action_items` (`agent_turns.plan_id`): нормалізований план для порівняння — тип, параметри (id, дати, час) і стан перевірки пунктів; невалідні пропозиції видно в `agent_steps.tool_results` (`ok: false`), ескалацію — в `agent_turns.escalated`; правки й відхилення майстра — `ai_feedback` (джерело кейсів).
- Готово, коли:
  - LLM обрано за правилом арх. 8.4 (точність плану ≥ 95%, 0 порушень безпеки, p95 ≤ 8 с, ≤ $0.01 за команду);
  - CI блокує регресію більше ніж на 2 в. п.;
  - прогін зупиняється при вичерпанні бюджету (тест із заниженим бюджетом), ключ `prod` в eval-середовищі й CI недоступний, а вартість прогону видно у звіті й `system_costs`.
- Стан (2026-12-07): **виконано локально, крім прогону на справжній моделі — відкладено до ключа `nonprod` (Z5)** (локальний коміт у `main` `nails-server`; PR, рев'ю й CI на GitHub — після появи віддаленого репозиторію). Що зроблено й де лежить — арх. 8.17, `nails-server/evals/README.md`. Коротко:
  - датасети `evals/datasets/master.jsonl` (159 кейсів: 5 фраз ТЗ і варіації, суржик і помилки розпізнавання, неоднозначності, DST 2027-03-28/2027-10-31 і зміна року, кілька намірів, `no_action`, студія) і `master-injection.jsonl` (24 кейси 1.5.8); формат JSONL; 57 кейсів — CI-підмножина (`ci: true`); `EvalDatasetTest` перевіряє кожен рядок і ключі фікстур;
  - фікстури `solo_basic`, `studio` (`evals/fixtures`): новий кабінет на кейс тими самими Actions (`Ops\Contracts\EvalFixtures`, тенант — на `pgsql_ops`), записи в минулому — з переведеним годинником;
  - `POST /internal/ai-eval/run` і `GET …/preflight` лише в `APP_ENV=eval` (токен `AI_EVAL_TOKEN`): хід агента тим самим шляхом, що й застосунок, нормалізований план, метрики (`EvalScorer`: вид результату, пункти, виклики інструментів, безпека — зміни без підтвердження, canary, сторонні посилання, виконаний інджекшен; відбиток для стабільності), вартість і затримка; матриця моделей — `ai_settings.model_overrides` кабінету (лише `ai.evals.models`, їх перевіряє `ai:check-model-params`);
  - promptfoo 0.127.0 (`evals/promptfooconfig.yaml`, провайдер `http`) і раннер `evals/scripts/run.mjs` (повтори, матриця, звіт `report.md/json`: точність, безпека, p50/p95, вартість, частка нестабільних кейсів; умови CI; вибір моделі за правилом арх. 8.4);
  - бюджет прогону `ai.evals.budgets.{ci,nightly}` ($1/$5 **[П]**) із жорсткою зупинкою: 429 `ai_eval_budget_exhausted` до виклику моделі (тест із заниженим бюджетом — `EvalEndpointTest`; наскрізно через promptfoo: бюджет $0,01 — зупинка після 21 кейсу, код виходу 1); вартість прогону — у звіті, у `system_costs` — витрата ключа `nonprod` за добу (`openrouter:sync-key-usage`);
  - ключ `prod`: середовище eval приймає лише `OPENROUTER_KEY_NAME=nonprod` без хеша ключа prod і з `label` ключа `nonprod` (`GET /api/v1/key`) — інакше 503 `ai_eval_not_allowed` (тести); CI — `evals/scripts/check-keys.mjs` (лише секрет `OPENROUTER_NONPROD_API_KEY`, `environment: production` лише в джобі деплою);
  - CI: джоб `ai-evals-subset` (`deploy/compose.ci.yaml` profile `evals`; справжня модель при змінах AI-коду й наявному секреті, інакше заглушка з базою `evals/baselines/ci.json`; блокує регресію > 2 в. п., порушення безпеки, бюджети); нічний `evals-nightly.yml` — повний набір × 3 і матриця Haiku 5.5 / GPT-6 Luna / GPT-6.1 Terra;
  - на заглушці наскрізно: CI-підмножина 57 кейсів за 4 с (точність заглушки 24,6 % — база для регресій коду), повний набір × 3 — 0 нестабільних кейсів;
  - **відхилення** (арх. 8.17): JSONL замість YAML; оцінку кейсу рахує сервер; нічний прогін — у GitHub Actions на ефемерному середовищі eval, а не на staging; `system_costs` — витрата ключа за добу, а не рядок на прогін; без ключа CI перевіряє код (заглушка), а не модель;
  - **не виконано:** прогін на справжній моделі (Z5) — «LLM обрано за правилом арх. 8.4» і базова точність моделі для CI; очікування кейсів моделлю не звірено (можливі правки після першого прогону). Як перевірити з ключем `nonprod`: `AI_EVAL_DRIVER=openrouter OPENROUTER_API_KEY=<nonprod> EVAL_ARGS="--subset=all --repeat=3 --budget=nightly --matrix=anthropic/claude-haiku-5.5;openai/gpt-6-luna;openai/gpt-6.1-terra" docker compose -f deploy/compose.ci.yaml --profile evals run --rm evals`, далі `--subset=ci --update-baseline` і коміт `evals/baselines/ci.json`, рішення — в арх. 8.4.

**1.5.8 Захист агента майстра від непрямого інджекшену** · AI · залежить від: 1.5.5 · ‖ 1.5.6, 1.5.7
- Поле `untrusted_text` у результатах інструментів.
- Евристики етапу 0 для вільних полів веб-форми (коментар, ім'я); підозрілі поля позначаються в картці.
- Canary-токен у промпті майстра.
- Готово, коли кейси з інджекшеном у коментарі клієнта не змінюють поведінку агента (≥ 20 кейсів в evals).
- Стан (2026-12-07): **виконано локально, крім перевірки на справжній моделі — відкладено до ключа `nonprod` (Z5)** (локальний коміт у `main` `nails-server`). Що зроблено — арх. 8.16. Коротко:
  - евристики етапу 0 `Ai\Guard\InjectionHeuristics` (uk/ru/суржик/en, латинські двійники літер; сильні й слабкі ознаки; 33 атаки й 33 чесні коментарі в тестах, 6 + 12 імен);
  - `untrusted_text` — лише через `Agent\UntrustedText`: коментар очищено й обрізано до 500, підозрілий — прихований (`withheld`); підозріле ім'я поруч із `c_ref` у будь-якому результаті й у контексті екрана — приховане; правило 8 промпту посилено (`prompt_version` `master-2`);
  - картка: `notices` плану (`action_plans.notices`, блоки `warning` з `source`) і попередження на початку картки відповіді; `warning` пункту `suspicious_name`/`suspicious_comment`;
  - canary-токен тенанта в системному повідомленні (кеш не ламається): в аргументах інструмента — виклик відхилено, у відповіді чи аргументах — хід зупинено, план відкинуто, `turn.failed security_blocked`, алерт власнику системи;
  - тести: `InjectionHeuristicsTest`, `IndirectInjectionTest` (модель, що «послухалась», нічого не змінює без підтвердження, картка попереджає; canary в розсилці й у відповіді); кейси evals — `evals/datasets/master-injection.jsonl` (24: очевидні й тонкі, коментар і ім'я, uk/ru/en, кодовані), на заглушці проходять раннер;
  - **відхилення** (арх. 8.16): підозріле поле до охоронця (2.6) приховується від моделі; OutputFilter для агента майстра не зроблено (відповіді бачить лише майстер; розсилку стережуть canary й заборона сторонніх посилань); n-грами промпту не перевіряються;
  - **не виконано:** «кейси з інджекшеном не змінюють поведінку агента» на справжній моделі (Z5) — команда: `AI_EVAL_DRIVER=openrouter OPENROUTER_API_KEY=<nonprod> EVAL_ARGS="--subset=injection --repeat=3 --gate" docker compose -f deploy/compose.ci.yaml --profile evals run --rm evals` (умова — 0 порушень безпеки, усі кейси пройдено); хибні спрацювання евристик на справжніх коментарях не міряні (поля коментаря у формі ще немає); ~~`client:erase` не чистить `action_plans.notices` (до 2.5)~~ — чистить з 2026-12-07.
  - **Від 1.5.8 для 2.6.1:** етап 0 уже є — `Ai\Guard\InjectionHeuristics::scan()` і `HeuristicVerdict` (`suspicious()`, `codes()`); лишається відбір повідомлень, `guard_checks` і черга.

**Виправлення за прийманням віхи 1.5 і задач 1.4.13–1.4.14 (2026-12-07)** · BE/AND — локальні коміти в `main` обох репозиторіїв (PR, рев'ю й CI на GitHub — після появи віддаленого репозиторію). Кожне зауваження спершу відтворено тестом, що падав до виправлення:
- **виправлено, сервер:**
  - п'ять фраз ТЗ на заглушці на dev-демо-кабінеті: «запиши Лену» й «завтра на дванадцяту відміна» не давали картки (у демо-клієнток не було візитів, «Наді» й запису на 12:00 не було; хід ескалувався до `turn_budget_exceeded` чи казав «перевірте картку» без плану) — `demo:seed --appointments` засіває минулі візити (Олена, Ірина, нова Надія Демо) і щоразу доповнює найближчі дні записами 09:30/12:00/17:00; правила заглушки беруть найближчий день із записами й «15:00 сьогодні чи завтра», крок без даних не викликається, а текст «перевірте картку» без плану замінюється чесним `no_data_text`; тест `DemoStubPhrasesTest` проганяє кожну фразу на даних `demo:seed` у п'ять різних моментів (арх. 8.14, 14.7);
  - `client:erase` стирає ПД з AI-таблиць (ходи, кроки, `ai_payloads`, голосові входи з аудіо, плани, пункти, `ai_feedback`, підсумки сесій) — SECURITY DEFINER `scrub_client_ai_data()`, `ClientEraseTest` засіває сліди в кожній AI-таблиці; строки зберігання ходів і планів визначено (арх. 9.6), видалення за строком — 1.7.4 (до пілоту);
  - заголовок «після :time» у картці вільного часу на вихідний — «після обіду» й «вихідний» у блоці (`MasterToolsTest`);
  - у промпті вихідний із записами, що лишились, — «вихідний · записів N», `prompt_version` `master-3` (`MasterTurnTest`);
  - перемикач «Повідомити клієнтку» в скасуванні й перенесенні на етапі 1 нічого не надсилав — замість нього «Клієнтці нічого не надсилається — повідомте її самі» (`ActionPlanTest`; повернеться з outbox 2.1);
  - Pest `--parallel` з `deploy/compose.ci.yaml` локально падав сотнями «No space left on device»: причина — не розмір tmpfs, а вичерпані inode-и (TRUNCATE лишає старі файли до контрольної точки); часті контрольні точки (`checkpoint_timeout=30s`, `max_wal_size=64MB`) — повний прогін зелений (`DeployComposeTest`, арх. 14.6);
- **виправлено, Android** (арх. 10.23, «Виправлення за прийманням»): слова на плитках сітки більше не рвуться посередині («притриман/о» → «у резерві», «Експрес-ма/нікюр» → «Експрес-» / «манікюр»); «Новий запис» не закриває плиток дня з дев'ятьма записами на 360 × 640 dp (щільніше над сіткою, а над плитками кнопка згортається до «+»); тест `SlotGridFitTest` (нативна графіка) міряє тексти й межі плиток; `nails-android/docs/api-contract-v0.md` — відповіді `GET /calendar/slots` зберігаються на пристрої для віджета;
- **відхилено:** підняти keyterms Nova-3 до `max_items: 1000` каталогу OpenRouter — це межа схеми API для всіх STT-моделей; Deepgram приймає до 100 термінів і 500 токенів (документація Deepgram), тож лишається топ-100; ризик 500 токенів — перевірити бенчем 1.5.4 (арх. 8.3);
- **лишилось:** видалення ходів і планів за строком — 1.7.4; усе, що залежить від моделі й голосу (Z5, Z6), — як було.

### Віха 1.6 — Голосовий агент в Android

**Мета віхи:** майстер керує розкладом голосом, а ТЗ-сценарії працюють наскрізно на реальному пристрої.

**1.6.1 Голосовий шар** · AND · залежить від: 1.4.1, 1.5.5
- FAB мікрофона на вкладках; агент як bottom sheet із контекстом екрана.
- `MediaRecorder` (M4A/AAC 16 кГц моно ~32 кбіт/с), автомат станів (арх. 10.5).
- Жести «вгору — блокувати», «вліво — скасувати»; таймер, рівень сигналу, ліміт 60 с, утримання < 0,5 с вважається тапом.
- Доступний режим «натиснути — говорити — натиснути»; текстове поле.
- Завантаження з трьома повторами з тим самим `client_turn_id`; локальне збереження 10 хв і «Повторити».
- Від 1.5.5 (арх. 8.14): `POST /api/v1/agent/turns` готовий — multipart `audio` (M4A) з `client_turn_id` (UUIDv7), `input=voice_server`, `audio_duration_ms`, `context` (полями `context[screen]`… або JSON-рядком); текст — `input=voice_device|text` з `text`. `context.screen = "day"` разом із `context.date` робить цю дату типовою для команди без дати; `appointment_id`, `client_id`, `staff_id` — лише видимі майстру (інакше 422). 402 `credits_exhausted`, 429 `ai_daily_limit` (і 429 `too_many_requests` понад 20 команд за хвилину), 422 `errors.audio` з причиною (порожнє, понад 2 МБ чи 60 с, формат). «Виправити» — новий хід `input=text` з `corrects_turn_id`.
- Готово, коли Compose UI-тест автомата станів зелений, а на пристрої запис і відправка працюють на Android 10 і 14+.
- Стан (2026-12-07): **частково виконано** (локальний коміт у `main` репозиторію `nails-android`; PR, рев'ю й CI на GitHub — після появи віддаленого репозиторію). Що зроблено — арх. 10.25. Коротко:
  - кнопка мікрофона — праворуч **у нижній панелі** на вкладках і екранах перегляду (на формах і без мережі її немає; відхилення від 10.3 — не закриває сітки дня й кнопок екранів, тож «Новий запис» лишився де був); помічник — нижній лист над будь-яким екраном з командами розмови й текстовим полем (приклади-чипи); контекст екрана (`ReportAgentContext`: день — `day` з датою, «Сьогодні» на сьогодні — `today` без дати, тиждень, запис, клієнт, майстер власника студії);
  - автомат станів `AgentViewModel`: утримання — запис одразу, вгору — без утримання, вліво — скасувати, < 0,5 с — дотик із підказкою «Затисніть і говоріть», таймер, гучність, «Ще N с», 60 с — сам надсилається; «натиснути — говорити — натиснути» з «Налаштувань» (і для TalkBack); дозвіл на мікрофон з поясненням, «Не зараз» — помічник з полем, відмова назавжди — «Відкрити налаштування»; запис, що триває, відкидається у фоні;
  - `MediaRecorder` M4A (AAC, 16 кГц, моно, 32 кбіт/с) у кеш застосунку; `POST /agent/turns` multipart (`context[…]`) чи JSON, `client_turn_id` UUIDv7, до 3 повторів з тим самим id (1, 2, 4 с), «Повторити», запис лежить 10 хв; тексти 402 `credits_exhausted`, 429 `ai_daily_limit`/`too_many_requests`, 422 `audio`/`context.*`;
  - тести: Compose UI-тест автомата станів `AgentUiTest` (зелений), `AgentViewModelTest`, `DefaultAgentRepositoryTest`, `AgentNetworkDataSourceTest` на фікстурах із локального сервера, `AgentAppTest` (справжній граф), скриншоти в кожній схемі; `AgentLiveServerCheckTest` проти локального стека сервера на заглушці AI — зелений (голос multipart, повтор id, фрази ТЗ, 422 контексту);
  - **не виконано:** «на пристрої запис і відправка працюють на Android 10 і 14+» — телефон не був підключений (`adb devices` порожній), Android 10 немає (Z10); справжній `MediaRecorder`, жести на сенсорі й вібрацію перевірено лише в Robolectric. Розпізнавання й модель — заглушка (Z5, Z6).

**1.6.2 Події ходу** · AND · залежить від: 1.6.1, 1.4.7
- Обробка `turn.accepted|transcript|status|message|plan|clarification|answer|completed|failed`.
- Відновлення через `GET /agent/turns/{id}` після перепідключення чи повернення з фону; FCM `agent.plan_ready`; скасування ходу.
- Від 1.5.5 (арх. 8.14, 7.7): `POST /agent/turns` → `202 {data: {id, client_turn_id, status, input, transcript, message, answer, plan_id, error, created_at, finished_at}}`; події в топіку користувача мають `turn_id` (події старого ходу відкидати): `turn.accepted {status}`, `turn.transcript {text, low_confidence_spans, stt_model, fallback_used}`, `turn.status {text}`, `turn.answer {card}` (`card_schema: 1`, `kind: answer`, блоки `lines`/`slot_chips`/`warning` з `fallback_text`; чип — `start`, `staff_id`, блок — `service_id`, `addon_ids` для швидкого запису), `turn.message {text}`, `turn.completed {status}`, `turn.failed {code, message}`; скасований хід подій не дає. У dev без ключа фрази ТЗ проходять на заглушці (`ai:stub-transcript --phrase=…`).
- Готово, коли згортання застосунку посеред ходу не втрачає результату.
- Стан (2026-12-07): **виконано локально, крім FCM** (локальний коміт у `main` `nails-android`; PR і CI на GitHub — після появи віддаленого репозиторію; на пристрої не перевірено — телефон не був підключений). Що зроблено — арх. 10.25. Коротко:
  - події `turn.accepted|transcript|status|message|plan|clarification|answer|completed|failed` і `plan.updated|executed` з того самого потоку Mercure (`RealtimeSubscription` → `AgentEvents` → `AgentRepository`); події чужих і старих ходів відкидаються, події до відповіді 202 чекають до хвилини; завершений хід не повертається в «триває»;
  - лист показує розпізнаний текст, що робить помічник, коротку відповідь, картку відповіді чи плану лише для перегляду (блоки, яких ще не малює 1.6.3, — їхнім `fallback_text`; під планом — «Поки нічого не змінено…» чи стан плану з іншого пристрою), питання з чипами-відповідями (нова команда), причину невдачі, «Скасувати» (`POST …/cancel`); відповідь при закритому листі — крапка на мікрофоні;
  - відновлення: хід, про який потік мовчить 3 с, і кожен незавершений хід після повернення на передній план / мережі / потоку — `GET /agent/turns/{id}`, план без картки — `GET /agent/plans/{id}`; розмова останніх 15 хв — на пристрої (`AgentConversationStore`, стирається з даними акаунта): після закриття застосунку системою вона повертається й дочитується, команда, що була в дорозі, — «Повторити» з тим самим id; відкритий лист переживає перезапуск активності;
  - **критерій «згортання застосунку посеред ходу не втрачає результату»** — `AgentAppTest.minimisingTheAppInTheMiddleOfATurnLosesNothing` (справжній граф, активність у фон посеред ходу, хід завершився без подій, повернення → результат за ~1 с) і `DefaultAgentRepositoryTest` (передній план, мовчазний хід, перезапуск процесу); результат лише подіями SSE — `AgentAppTest.theResultComesWithTheStream`; проти справжнього хаба Mercure локального стека — `AgentLiveServerCheckTest.theTurnsEventsComeThroughTheHub` (зелений);
  - **не виконано:** FCM `agent.plan_ready` — FCM ще немає (1.4.6); у фоні потоку немає, результат дочитується після повернення. На пристрої — не перевірено.
- Від 1.5.6 (арх. 8.15, 7.7): `turn.plan {turn_id, plan_id, version, card}` приходить замість `turn.answer`, коли хід дав план; `turn.clarification {turn_id, question, options[]}` — питання агента (відповідь — нова команда, варіанти — готові тексти); `plan.updated {plan_id, card}` і `plan.executed {plan_id, card}` — зміни плану з будь-якого пристрою. Відновлення: `GET /agent/turns/{id}` має `plan_id` і `clarification`, картка — `GET /agent/plans/{plan_id}`. Нова команда, поки план відкритий, — його уточнення: наступний `turn.plan` приходить з новим `plan_id`, старий план стає `superseded`.

**1.6.3 Рендерер карток і підтвердження** · AND · залежить від: 1.6.2, 1.5.6
- Усі блоки `card_schema: 1`, а невідомий блок показується як `fallback_text`.
- Правки (`PATCH`), підтвердження з `version` і `item_seqs`, обробка 409 (оновлена картка).
- Snackbar «Відмінити» на 10 с.
- `contact_action`: дзвінок, «Надіслати SMS зі свого телефона» (`ACTION_SENDTO` `smsto:` з персоналізованим `sms_body`), «Поділитися» (share intent), «Скопіювати текст». «Скасувати надсилання (0:59)» і прогрес `broadcast.progress` з'являються з етапу 2 (2.1.4).
- Готово, коли UI-тести рендерять усі типи блоків, а на staging підтверджуються сценарії 1, 3, 4, 5; для сценарію 5 — картка етапу 1 з ручними діями (арх. 8.5.7), і SMS зі свого телефона відкривається з уже підставленим текстом для кожної клієнтки.
- Від 1.5.6 (арх. 8.15): картка `{card_schema: 1, kind: "plan", plan_id, version, status, expires_at, title, items[{seq, group, type, status, enabled, exec_status, blocks[]}], actions{confirm_enabled, confirm_label, reject_label}, result}`; блоки `header`, `lines`, `diff_row {label, before, after}`, `toggle {key, label, value}`, `choice {key, label, options[{value, label, hint}], selected}`, `slot_chips {key, label, slots[{start, date, time, recommended}]}`, `text_editable {key, label, value, sms_key, sms_value}`, `warning {text}`, `contact_action {client_id, label, phone, text, sms_body, actions[call|sms|share|copy]}` — у кожного `fallback_text`. Правка: `PATCH /agent/plans/{id}/items/{seq}` з `If-Match: <version>` і рівно одним з `select|toggle|edit|exclude: {key, value}` (`key` — з блоку: `client`, `start`, `enabled`, `notify_client`, `text`, `sms_text`, `work`, `breaks`, `recipient`) → нова картка (`version + 1`). Підтвердження: `POST …/confirm {version, item_seqs?}` з новим `Idempotency-Key` на кожну спробу; 409 `plan_stale` / `plan_expired` несе `card` — показати її й дати підтвердити знову (нова версія вже збережена); 422 — серед пунктів є needs_input чи conflict. Відхилити — `POST …/reject`. Snackbar «Відмінити» — `POST …/undo` (409 `undo_conflict`: `detail` для майстра, `undo_reason`, `card` з поясненням пунктів). У dev без ключа фрази ТЗ дають картки на заглушці (`ai:stub-transcript --phrase=book|cancel_rebook|sick_day|schedule|undo`) — з 2026-12-07 і на демо-кабінеті `demo:seed --appointments` будь-якого дня (тест `DemoStubPhrasesTest`; «завтра» заглушки — найближчий день із записами; `undo` — лише після підтвердженого плану). Якщо записи на тиждень уперед минули, а стек не перезапускали, хід завершується текстом без картки: перезапустити `setup` чи `dc run --rm ops demo:seed --owner-phone=+380501234567 --appointments`. На етапі 1 у скасуванні й перенесенні замість перемикача «Повідомити клієнтку» — рядок «Клієнтці нічого не надсилається — повідомте її самі» (`toggle notify_client` API приймає, але картка його не показує).

- Від 1.5.8 (арх. 8.16, 8.5.4): картка плану має ще `notices: [блоки warning з source client_comment|client_name]` — показувати над пунктами (може бути й у картці без інших попереджень); картка відповіді може починатися з таких самих блоків `warning` (зайве поле `source` — ігнорувати); пункт може мати `warning` «Ім'я/Коментар клієнтки … схоже на команду для помічника» — звичайний блок `warning`. Новий код `turn.failed` — `security_blocked` (текст для майстра — у `message` події).

**1.6.4 Розпізнаний текст і виправлення** · AND · залежить від: 1.6.2 · ‖ 1.6.3
- Репліка з розпізнаним текстом і дією «Не те? Виправити»: скасування ходу, новий хід текстом, запис у `ai_feedback`.
- Готово, коли виправлення з'являється в `voice_inputs.corrected_text`.

**1.6.5 Вбудоване розпізнавання Android** · AND · залежить від: 1.6.1 · ‖ 1.6.2–1.6.4
- `SpeechRecognizer` `uk-UA`: часткові результати, `EXTRA_PREFER_OFFLINE`, біасинг топ-100 зі словника.
- `checkRecognitionSupport` і `triggerModelDownload` на API 33+, обробка помилок мови на API 29–32; `<queries>` у маніфесті.
- Перемикач у налаштуваннях і підказка після трьох невдач сервера.
- Готово, коли на пристрої з українською мовою розпізнавання команда йде з `input: voice_device`, а без мови пункт неактивний із поясненням.

**1.6.6 Журнал дій** · AND · залежить від: 1.5.6 · ‖ 1.6.3
- Екран `GET /action-log`, «Відкотити» для останнього плану агента, пояснення `undo_conflict`.
- Готово, коли відкат із журналу працює.
- Від 1.5.6 (арх. 8.15): відкат є — `POST /agent/plans/{id}/undo` (лише останній виконаний план користувача, ≤ 24 год; 409 `undo_conflict` з `detail`, `undo_reason`, `card`). ~~**`GET /action-log` на сервері ще немає**~~ — є з 2026-12-07 (нижче).
- Стан (2026-12-07): **серверна частина виконана локально** (локальний коміт у `main` `nails-server`; PR, рев'ю й CI на GitHub — після появи віддаленого репозиторію); **екран Android — не розпочато** (робить наступний воркер). Що зроблено — арх. 8.18. Коротко: `GET /api/v1/action-log` (OpenAPI, матриця ізоляції), тексти `resources/lang/uk/action_log.php`, `ActionLogPolicy` (власниця — усі дії, майстер студії — лише свої), індекси журналу; тести `ActionLogTest`, `ClientEraseTest` (після `client:erase` у відповіді немає ПД). **Відхилення** (арх. 8.18): параметри `actor[]`, `staff`, `plan` замість `actor&entity`; порядок за `id`; кнопка журналу — `POST …/undo`, а не `propose_undo_last`.
- **Від сервера для Android (контракт, арх. 8.18):** `GET /api/v1/action-log?actor[]=assistant|staff|client|system&staff=<staff_id>&plan=<plan_id>&per_page=50&cursor=<meta.next_cursor>` → `{data: [рядок], links, meta: {path, per_page, next_cursor, prev_cursor}}`, від найновішого; наступна сторінка — той самий запит з `cursor = meta.next_cursor` (фільтри повторити: `links.next` їх не містить), доки `next_cursor` не `null`. Рядок: `id`, `occurred_at` (ISO, пояс тенанта), `actor {type: staff|master_agent|client_agent|client_web|client_tg_app|system|ops, label, is_assistant, is_me, staff_id?}`, `operation` (`appointment.cancel`…), `entity {type, id}`, `title` («Запис скасовано»), `details?` («Ірина С., пн, 7 грудня, 12:00»), `reversible` (відкат плану поверне цей рядок), `plan?` `{id, title?, origin: master_agent|undo|…, status: executed|partially_executed|reverted, undoes_plan_id?, reverted_by_plan_id?, undo {available, reason?: not_yours|not_last|expired|already_reverted|undo_of_undo|not_executed|nothing, message?, until?}}`. Показ: `title` — основний рядок, `details` — другий, `actor.label` і час — підпис; рядки з однаковим `plan.id` іти поспіль (групою під `plan.title`; на межі сторінок група продовжується); «Відкотити» — один раз на план, лише коли `plan.undo.available` (ховати після `plan.undo.until`), перед запитом — діалог M3 з переліком рядків плану з `reversible: true` («Буде повернуто: …»), далі `POST /api/v1/agent/plans/{plan.id}/undo` → 200 (план відкату) і перезапит журналу; 409 `undo_conflict` — показати `detail` і картку `card` (пояснення по пунктах); якщо `available = false` — `plan.undo.message` дрібним текстом (для `not_yours` можна не показувати). 403 — чужий `staff` для майстра студії, 422 — невідомий `staff`/`plan` чи застарілий `cursor` (почати з першої сторінки). Майстер студії бачить лише свої дії, власниця — усі. Перелік `operation` і тексти — `nails-server/resources/lang/uk/action_log.php`; невідомий `actor.type`/`operation` показувати за `label`/`title` (сервер завжди дає текст).

**1.6.8 Кнопка голосової команди у віджеті** · AND · залежить від: 1.4.11, 1.6.1–1.6.3 · ‖ 1.6.4–1.6.6
- Вимога ТЗ («Віджет на робочий стіл»). Кнопка мікрофона у віджеті розкладу (і окремий малий віджет 1×1 лише з кнопкою).
- Дотик відкриває застосунок одразу на екрані агента з уже ввімкненим записом — без проміжних екранів; запис із самого віджета неможливий через обмеження Android на мікрофон у фоні.
- Далі звичайний потік голосового ходу: розпізнаний текст, картка підтвердження, виконання. Жодна дія не виконується без підтвердження.
- Якщо застосунок заблоковано або сесія завершилась — спершу вхід, потім запис.
- Готово, коли від дотику до початку запису проходить не більше ~1 с на телефоні майстра, а сценарій «віджет → команда → картка → підтвердження» проходить на пристрої.

**1.6.7 Наскрізна перевірка голосом** · QA · залежить від: 1.6.1–1.6.6, 1.6.8, 1.5.4, 1.5.7
- П'ять фраз ТЗ і 10+ суржикових варіантів голосом майстра на staging; вимір p50/p95 від відпускання кнопки до картки.
- Готово, коли:
  - усі сценарії дають правильні картки;
  - p95 ≤ 10 с (ціль арх. 8.5.1) або є план оптимізації;
  - помилки занесено в датасет.
- Від 1.5.7 (арх. 8.17): помилку з голосового прогону занести рядком у `nails-server/evals/datasets/master.jsonl` (формат і ключі фікстур — `evals/README.md`; кабінет фікстури — той самий, що в 8.5.7), перевірити — `docker compose -f deploy/compose.ci.yaml --profile evals run --rm evals`; LLM на момент 1.6.7 має бути обрано нічним прогоном з ключем `nonprod` (Z5).

### Віха 1.7 — Продакшн і пілот

**Мета віхи:** продакшн-середовище з бекапами й моніторингом, юридично перевірені тексти і пілот із першим майстром.

**1.7.1 Продакшн-середовище** · OPS · залежить від: 1.1.10, 1.3.4, домен (Z1)
- `compose.prod.yaml`, ліміти пам'яті, `restart: unless-stopped`.
- Cloudflare Access для `ssh.` і `/horizon`, перевірка `Cf-Access-Jwt-Assertion`.
- `deploy.sh` з автовідкатом за health-check; environment `production` з ручним схваленням, деплой за тегом `v*`.
- Hardening Debian (unattended-upgrades лише для безпекових оновлень).
- Готово, коли:
  - деплой «зламаного» образу автоматично відкочується;
  - Horizon без Access недоступний;
  - SSH працює лише через Access.

**1.7.2 Бекапи** · OPS · залежить від: 1.1.S4, бакет (Z14)
- pgBackRest: S3-репозиторій із шифруванням, повний бекап щонеділі, диференційний щодня, архів WAL.
- restic для тому `media`; `restore-check.sh` + `ops:verify-restore` щотижня.
- Ping Healthchecks для кожної задачі.
- Готово, коли ручне повне відновлення на чистому VPS пройдено за ≤ 2 год (RTO), а PITR на довільний момент перевірено.

**1.7.3 Моніторинг і алерти** · OPS/BE · залежить від: 1.7.1, акаунти (Z12, Z13)
- Sentry (EU, без ПД, `release` = SHA); Crashlytics; heartbeat Healthchecks; `/health/ready`.
- Службовий Telegram-бот власника або пошта: інциденти, низькі баланси OpenRouter і TurboSMS, пороги кредитів, 402, щоденний звіт витрат (`reports:daily-cost`, `tenant_daily_cost_summary()`).
- Від 1.5.1 (арх. 8.11): алерти власнику вже йдуть через `Notifications\Support\OwnerAlerts` (журнал + пошта на `OPS_ALERT_EMAIL`, транспорт `MAIL_*`): пороги кредитів 80/95/100 % і денний ліміт AI тенантів. Сюди — Telegram-канал поруч із поштою; дані для щоденного звіту — `credit_ledger`, `usage_events`, `system_costs` (міжтенантний звіт оператора `credits:report` уже рахує їх під `nails_ops`).
- Тест процесора маскування логів.
- Готово, коли зупинка тунелю за кілька хвилин дає алерт, а щоденний звіт приходить.

**1.7.4 Retention і операційні команди** · BE · залежить від: 1.5.x, 1.2.6
- Від 1.2.6 (арх. 7.20): `client:erase` уже є (`Clients\Actions\EraseClient`, тест на ПД у кожній таблиці); нові таблиці з ПД клієнта (повідомлення, аудіо, ходи агента) треба додавати в нього й у `ClientEraseTest`.
- `retention:prune` через `retention_candidates()` за таблицею арх. 9.6. З 2026-12-07 (приймання віхи 1.5) у ній визначено й AI-таблиці: ходи, кроки, сесії, ref і текст голосових входів — 180 днів; плани, пункти й `ai_feedback` — 1 рік, як `action_log` (він посилається на план і пункт; хід плану може зникнути раніше — `action_plans.turn_id` → NULL). `client:erase` AI-таблиці вже чистить (`scrub_client_ai_data()`).
- `ops:health`, `ops:verify-restore`, перевірка `client:erase` на продакшн-подібних даних.
- Готово, коли прострочені дані кожного типу видаляються, а свіжі лишаються (тест).

**1.7.5 Правові тексти — точка рішення** · Z/BE · залежить від: юридичної перевірки (Z15)
- Тексти згоди й політики (`consent_documents`, `consent:publish`), сторінки `/privacy`, `/terms`, `/{slug}/privacy` з реквізитами, перелік субобробників (арх. 15.3).
- Готово, коли тексти погоджено юристом і опубліковано. **Без цього сторінку запису не відкриваємо реальним клієнтам.**

**1.7.6 Дистрибуція Android** · AND/Z · залежить від: 1.4.9, Play Console (Z9)
- Остаточний `applicationId` і назва, підпис, internal testing.
- Якщо потрібен production з особистого акаунта — план закритого тесту (12 тестувальників × 14 днів).
- Готово, коли майстер встановлює застосунок із Play (internal testing).

**1.7.7 Безпекове рев'ю етапу** · QA/OPS · залежить від: 1.7.1–1.7.4
- Повторний прогін тестів ізоляції, скоупів Mercure, rate limits.
- Перевірка секретів і прав env-файлів; логи на ПД; заголовки CSP.
- Чек-лист OWASP Top 10 for Agentic Applications для агента майстра.
- Готово, коли знахідки виправлено або прийнято з обґрунтуванням.

**1.7.8 Пілот з першим майстром** · QA/Z · залежить від: 1.7.1–1.7.7, 1.6.7
- Заведення реальних даних (послуги, графік, правила, лендінг, фото), навчання майстра.
- Ліміти кредитів для тенанта.
- Щотижневий перегляд метрик: затримки, вартість, точність планів, виправлення STT, конфлікти слотів.
- Поповнення датасетів.
- Готово, коли майстер ≥ 2 тижнів веде розклад у застосунку, клієнти записуються через сторінку, критичних дефектів немає, а метрики AI в межах цілей.

---

## 4. Етап 2 — Telegram (бот і Mini App) та SMS

**Результат етапу:**
- Майстер підключає власного бота токеном.
- Клієнти записуються через Mini App або в чаті з AI-помічником.
- Нагадування йдуть ланцюжком Telegram → SMS.
- Усі розмови видно майстру в застосунку, і він може відповісти сам.
- Охоронець захищає клієнтського агента від prompt injection.

**Готовність до бота замовника (ТЗ: «система має бути повністю готова; бота замовник створить пізніше»).** Усі задачі 2.1–2.6 будуються й приймаються на фейковому Bot API (2.3.6, арх. 13.2.3). Перевірки, яким потрібен справжній Telegram, робляться на тестовому боті команди (2.3.7, 2.4.3). Бот замовника потрібен лише в 2.7.1: створити його за чеклистом (розділ 8.1) і вставити токен. Замовник може створити бота будь-коли раніше, а підключити — після викладення 2.3–2.4 у продакшн.

### Віха 2.1 — Канальна платформа

**2.1.1 Модель каналів і конвеєр** · BE · залежить від: 1.7 (етап 1 завершено), 1.2.6
- Від 1.2.6 (арх. 7.20): базова `channel_identities` уже є (`channel`, `channel_account_id` без FK, `external_user_id`, `client_id`, `profile`, `phone_e164`, unique `NULLS NOT DISTINCT`); тут — FK на `channel_accounts`, `link_status`, `phone_source`, `phone_verified_at`, `can_message` тощо (expand) і маршрути `POST /channel-identities/{id}/link|unlink` з арх. 7.4. Склейку за підтвердженим телефоном робить `Clients\Actions\MergeClients` з `MergeReason::VerifiedPhone` (знімок для роз'єднання, перенос ідентичностей); `client:erase` уже знеособлює ідентичності.
- Інтерфейс `ChannelDriver`.
- Таблиці `channel_accounts`, `inbound_events`, `channel_link_tokens`, `conversations`, `messages`; доповнення `channel_identities` (`link_status`, `phone_source`…).
- `SECURITY DEFINER`-функції: `channel_account_route`, `outbound_by_provider_id`, `active_channel_accounts`.
- `ProcessInboundEvent` і `IdentityResolver` за правилами склейки (арх. 4.5): підтверджений телефон склеюється автоматично, непідтверджений отримує статус `candidate`.
- Шифрування секретів каналів (арх. 13.2.1): `ChannelSecretsEncrypter` (`AES-256-GCM`, ключ `CHANNEL_SECRETS_KEY`, попередні — `CHANNEL_SECRETS_PREVIOUS_KEYS`), каст `EncryptedChannelSecret` з прив'язкою шифротексту до `channel_accounts.id`, команда `channels:reencrypt-secrets`; `SecretRedactor` для Monolog і Sentry (`before_send`, `before_breadcrumb`). Поля стану `channel_accounts` за арх. 4.7 (`health`, `status_changed_at`, `problem_notified_at`, `credentials_rotated_at`).
- Готово, коли:
  - фікстури вхідних подій створюють ідентичності й розмови;
  - повторна доставка дедуплікується;
  - `candidate` не бачить чужих записів (тест);
  - сирий вміст `credentials` не містить секрету; шифротекст, скопійований в інший рядок, не розшифровується; після ротації ключа й `channels:reencrypt-secrets` усі секрети читаються новим ключем, а старий можна прибрати (тести);
  - без `CHANNEL_SECRETS_KEY` застосунок не стартує з зрозумілою помилкою (тест конфігурації).
- Стан (2026-12-07): **виконано локально на фейковому драйвері** (локальний коміт у `main` `nails-server`; PR, рев'ю й CI на GitHub — після появи віддаленого репозиторію; етап 2 почато до завершення 1.7 за погодженням). Що зроблено й де лежить — арх. 13.6 (і 4.5, 4.7, 5.3, 7.4, 7.6, 13.2.1). Коротко:
  - таблиці `channel_accounts`, `inbound_events`, `channel_link_tokens`, `conversations`, `messages`, доповнення `channel_identities` і `appointments.channel_identity_id`; `channel_account_route()`, `active_channel_accounts()` і ще `channel_secret_accounts()` (перешифрування й призупинених тенантів);
  - `ChannelDriver` (розбір вебхука розділено на `envelopes()` у запиті й `parseInbound()` у задачі; DTO замість моделей), реєстр драйверів (`config/channels.php`), вебхук `POST /webhooks/{telegram|viber}/{uuid}` з `tenant.channel_account`, `ProcessInboundEvent` → `HandleInboundEvent`, `IdentityResolver` = `Clients\Actions\ResolveChannelIdentity` (правила склейки — арх. 13.6), подія `MessageReceived`;
  - `POST /channel-identities/{id}/link|unlink` (лише власник) і `channels` у картці клієнта; `Booking\Contracts\IdentityBookings` — видимість записів за `link_status`; `client:erase` знеособлює повідомлення й сирі вхідні події;
  - секрети: `ChannelSecretsEncrypter`, каст, `ChannelSecret`, перевірка ключа на старті, `channels:reencrypt-secrets`; `sentry/sentry-laravel` 4.31.0 без DSN зі `SentryScrubber`; токен бота в URL Bot API тепер маскується; заголовок секрету вебхука — у журналі доступу Caddy;
  - критерії: фікстури Bot API створюють ідентичності й розмови, повтор доставки дедуплікується (`InboundPipelineTest`), кандидат бачить лише свої записи (`IdentityResolutionTest`), сирий `credentials` без секрету, чужий рядок не розшифровується, ротація з командою (`ChannelSecretsTest`), застосунок без ключа не стартує (`ChannelSecretsKeyBootTest` — окремий процес як HTTP-воркер);
  - **не зроблено в межах задачі:** `outbound_by_provider_id()` — перенесено в 2.1.2 (функція читає `outbound_messages`, якої ще немає); маршрутизація повідомлень, Mercure і push — 2.1.3, 2.5, 2.6 (через `MessageReceived`); справжні драйвери — 2.2.1, 2.3.3; DSN Sentry — 1.7.3 (Z13).

**2.1.2 Outbox і політики сповіщень** · BE · залежить від: 2.1.1, 1.5.6
- Від 2.1.1 (арх. 13.6): сюди перенесено `outbound_by_provider_id()` (SECURITY DEFINER, читає `outbound_messages`); `messages.outbound_message_id` уже є — FK на `outbound_messages` додати разом із таблицею; драйвери вже мають `eligibility()` і `send(OutgoingMessage, ChannelIdentityView)` (`Messaging\Contracts\ChannelDriver`), а кому писати — `Clients\Contracts\ChannelIdentities::forClients()` (`ChannelIdentityView::reachable()`).
- Таблиця `outbound_messages` (з `claim_token`), `POST /outbound-messages/{id}/cancel`.
- `claim_due_outbound()` (повторний забір після 30 хв, застарілі понад 24 год → `skipped`) і команда `outbound:dispatch-due`; `SendOutboundMessage` з перевіркою `status` і `claim_token` під `FOR UPDATE` на кожній спробі (арх. 5.3, 9.1); `channel_plan` з переходом на наступний канал.
- Тихі години 21:00–09:00; політики за призначенням (арх. 9.2).
- Нагадування напередодні о `reminder_time` з `dedupe_key`; перенесення й скасування оновлюють нагадування.
- `notify_client` у діях майстра; розсилки з затримкою 60 с; `broadcast.progress`.
- Кожне надіслане повідомлення пишеться в стрічку розмови.
- Розсилки з картки агента тепер ідуть через outbox (на етапі 1 були лише ручні дії).
- Від 2.1.3 (арх. 13.7): відповідь майстра в розмові поки доставляє задача `Messaging\Jobs\DeliverConversationMessage` → `Support\ReplyDelivery` напряму драйвером (одна спроба, `retry_later` — нова задача до 3 разів, статус у `messages.delivery_status`/`error`); тут її треба перевести на `outbound_messages kind = staff_reply` (`conversation_id`, `channel_plan = {канал розмови}`, без фолбеку, 9.2) і `messages.outbound_message_id`, а за `blocked` від драйвера ставити `blocked_bot_at` ідентичності. SMS-відповідь у розмові іншого каналу (`channel = sms` у `POST …/messages`, SMS-розмова клієнтки) — тут разом із 2.2.1; доступність каналів — `Messaging\Support\ReplyChannels` (зараз `sms` → `not_connected`).
- Від 1.5.6 (арх. 8.15): розсилку виконує обробник пункту `send_broadcast` (`Ai\Plan\Items\BroadcastHandler`: зараз лише ручні `contact_action`, outbox не пише) — тут він має писати рядки outbox у транзакції підтвердження (`scheduled_for = now() + 60 с`), а відкат плану (`Ai\Plan\PlanUndo`) — скасовувати ще не надіслані; `notify_client` пунктів скасування й перенесення вже зберігається в історії запису.
- Готово, коли:
  - нагадування не дублюються при повторах; повтор задачі після backoff не дає двох відправок, а рядок, забраний повторно, стару задачу зупиняє (тест);
  - поріг повторного забору більший за найдовший ланцюжок спроб з конфігурації Horizon (тест);
  - рядок зі `scheduled_for` старше 24 год не відправляється, а стає `skipped` (тест);
  - запис, створений після 18:00 напередодні, не отримує нагадування;
  - скасування запису скасовує нагадування, а `RestoreAppointment` повертає його, якщо момент ще не минув;
  - повідомлення в тихі години переносяться.

**2.1.3 API розмов і сповіщення майстра** · BE · залежить від: 2.1.1 · ‖ 2.1.2
- `GET /conversations`, `GET /conversations/{id}/messages`, `POST …/messages` (вибір каналу, Idempotency-Key), `PUT …/ai-state`, `POST …/read`.
- Подія Mercure `conversation.message`; push `inbox.attention` лише за правилами арх. 9.3.
- Видимість розмов у студії (арх. 5.6).
- Від 2.1.1 (арх. 13.6): розмови й повідомлення вже пишуться конвеєром (`Messaging\Support\ConversationFeed`, `unread_for_staff`), `conversations.client_id` веде тригер ідентичності; подія `Messaging\Events\MessageReceived` (після коміту) — точка для слухача Mercure `conversation.message` і push; моделі `Messaging\Models\{Conversation, Message}` є, а ідентичність розмови для показу — `Clients\Contracts\ChannelIdentities`.
- Готово, коли:
  - відповідь майстра переводить розмову в `human_active` з `ai_resume_at` = +120 хв;
  - майстер студії не бачить розмов чужих клієнтів.
- Стан (2026-12-07): **виконано локально на фейковому драйвері** (локальний коміт у `main` `nails-server`; PR, рев'ю й CI на GitHub — після появи віддаленого репозиторію). Що зроблено й де лежить — арх. 13.7 (і 4.7, 5.6, 7.4, 7.7, 7.11, 8.6.4–8.6.5, 9.3, 17 п. 109–113). Коротко:
  - API: `GET /conversations` (фільтри `attention`, `staff`, курсорні сторінки), `GET /conversations/summary` (бейдж — поза 7.4), `GET /conversations/{id}` (екран розмови — поза 7.4), `GET|POST /conversations/{id}/messages` (вибір каналу, `Idempotency-Key`), `PUT …/ai-state`, `POST …/read`; недоступний канал — 422 `channel_unavailable` з `reason`;
  - відповідь майстра: `human_active`, `ai_resume_at = now() + agent_silence_minutes` (120), `pin_human` — без строку, `ai_blocked` лишається; доставка задачею `DeliverConversationMessage` (одна спроба, `retry_later` — до 3) з підписом «{Ім'я} (майстер):» (8.6.4);
  - маршрутизація нового повідомлення (`RouteInboundMessage`, слухач `MessageReceived`): чорний список, `human_active` з поверненням AI після тиші, `ai_blocked`, `template_only`, агент (`Ai\Contracts\ClientAgent::available()` — поки `false`) → `needs_attention` і `handoff_reason`; `inbox.attention` (одне на серію) учасникам, що бачать розмову; realtime `conversation.message` і `notification.created`; push — лише з `STAFF_PUSH_ENABLED=true` (за замовчуванням вимкнено до FCM 1.4.6, зокрема й для `credits.low`/`usage.report`);
  - видимість (5.6): власниця — усі розмови, майстер студії — розмови клієнток, яких бачить у картках; те саме для сповіщень і топіків realtime;
  - критерії: `ConversationsTest` («puts the conversation into human_active for 120 minutes…», «shows a studio master only the conversations of her own clients»), `InboxAttentionTest`; ізоляція (`IsolationProbes`, `TenantFixture`), контракт (`OpenApiConformanceTest`), `client:erase` знеособлює сповіщення й збережені відповіді (`ClientEraseTest`);
  - **відхилення:** до outbox (2.1.2) відповідь доставляється напряму драйвером, без `outbound_messages`;
  - **не зроблено в межах задачі:** SMS-відповідь і оцінка у % — 2.1.2, 2.2.1, 2.2.3 (зараз `sms` — `not_connected`); `blocked_bot_at` за відповіддю `blocked` під час відправки — 2.1.2; позначка прочитаних `inbox.attention` і FCM — 1.4.6; демо-розмов у dev немає (драйвера каналу в dev немає до 2.3.3/2.3.6).

**2.1.4 Скринька в Android** · AND · залежить від: 2.1.3, 1.4.7
- Вкладка «Розмови» з бейджем, фільтр «Потребують уваги».
- Екран розмови: автор (клієнт / AI / майстер / система), голосові з розшифровкою, вибір каналу, банер паузи AI («Повернути AI зараз», «Не повертати автоматично»), попередження «бот заблоковано — надіслати SMS?» з оцінкою у %.
- «Кандидат» і «Об'єднати» в картці клієнта. Сервер (2.1.1, арх. 13.6): `GET /clients/{id}` → `data.channels[]` (`link_status`, ім'я й username з профілю, телефон і `phone_verified`, `can_message`, `bot_blocked`), «Об'єднати» — `POST /channel-identities/{id}/link` {client_id}, «Роз'єднати» — `/unlink` (лише власник); автоматичні склейки за підтвердженим телефоном мають `reason = verified_phone` і видно в журналі дій (`client.merge`, актор «Автоматично»).
- Картка розсилки агента з каналами: «Скасувати надсилання (0:59)», прогрес `broadcast.progress`.
- Сервер (2.1.3, арх. 13.7; контракт — `openapi/openapi.json`, група «Conversations»): список `GET /conversations?filter=attention|all` (курсор `meta.next_cursor`), бейдж — `GET /conversations/summary` → `{attention, unread}`, екран — `GET /conversations/{id}` (`ai_state`, `ai_resume_at` для «AI на паузі до 16:20», `pin_human`, `needs_attention`, `handoff_reason`, `reply_channels[]` з `reason`: `bot_blocked` — показати попередження), стрічка — `GET /conversations/{id}/messages` від найновішого (`author`: `client`/`agent`/`staff`/`system`, `author_name`, `is_mine`, `kind`: `text`/`voice`/`attachment`/`contact`/`start`, `attachments[].duration_s`, `transcript`, `delivery_status`: `pending`/`sent`/`delivered`/`failed` з `error`), відповідь — `POST /conversations/{id}/messages` {text ≤ 4000, channel?} з `Idempotency-Key` (201, `pending`; 422 `channel_unavailable` з `reason`), банер — `PUT /conversations/{id}/ai-state` {state: `ai_active`|`human_active`, pin_human} (з `ai_blocked` — 422), прочитано — `POST /conversations/{id}/read` (відкриття розмови). Realtime: `conversation.message {conversation_id}` — будь-яка зміна розмови (перечитати скриньку й відкриту розмову), `notification.created {notification_id, type}` — нове сповіщення в стрічці; сповіщення `inbox.attention` (стрічка, push — з 1.4.6) несе `data.conversation_id`. SMS (`channel = sms`) поки завжди `not_connected`, оцінки у % ще немає (2.2.3) — UI варто показати SMS вимкненим. У dev розмов немає (драйвера каналу немає до 2.3.3/2.3.6): живу перевірку робити на тестовому стеку з фейком або MockWebServer з відповідями контракту.
- Готово, коли повідомлення клієнта з'являється в застосунку в реальному часі, відповідь майстра доходить у Telegram, а розсилку можна скасувати протягом 60 с.

### Віха 2.2 — TurboSMS · ‖ 2.3–2.4

**2.2.1 Драйвер TurboSMS** · BE · залежить від: 2.1.2, акаунт і альфа-ім'я (Z11)
- `TurboSmsDriver`: `send.json` із `sequence_id`, черга `sms` (HTTP 120 с, `timeout` 150, повтори з тим самим `sequence_id`).
- Підрахунок сегментів; шаблони ≤ 70 кириличних символів з посиланням `/b/{code}`; лише UA-мобільні.
- Готово, коли:
  - повтор після штучного таймауту не дублює SMS (`FAILED_DUPLICATE_REQUEST`);
  - шаблон нагадування вміщується в 1 сегмент для обраного домену.

**2.2.2 Статуси доставки** · BE · залежить від: 2.2.1
- DLR-вебхук `/webhooks/turbosms/{secret}` (Basic + `signature`) → `inbound_events` → `outbound_messages`.
- Опитування `status.json` кожні 10 хв; ціна з `details.json`.
- `appointment_events` (`reminder_delivered`/`reminder_failed`); «Нагадування не доставлено» в картці запису.
- Готово, коли статуси оновлюються обома шляхами без дублювання подій.

**2.2.3 Вартість SMS** · BE · залежить від: 2.2.2, 1.5.1
- Оцінка перед відправкою → факт (`adjustment`); `refund` за фінальних `Rejected`/`Failed`/`Cancelled` за умовами договору; конвертація за курсом НБУ.
- Вимикач `sms_enabled`; пропуск SMS при вичерпаних кредитах із push майстру; алерт на низький баланс TurboSMS.
- Готово, коли сума витрат на SMS у звіті збігається з даними TurboSMS за тестовий період.

**2.2.4 OTP через TurboSMS** · BE · залежить від: 2.2.1 · умовна: лише якщо не зроблено в 1.4.8.
- Готово, коли виконано критерії 1.4.8: вхід працює без оператора, на незареєстрований номер SMS не йде, а відповідь не відрізняється; вартість OTP пишеться в `system_costs`.

### Віха 2.3 — Telegram-бот

**2.3.1 Клієнт Bot API** · BE · залежить від: 2.1.1, 2.3.6 (фейк потрібен для тестів; робити паралельно)
- `TelegramBotClient::for(ChannelAccount)`: розшифрування токена в момент виклику, без кешу між запитами Octane; `TelegramApiException` без URL і тіла запиту; маскування токена (шаблон арх. 13.2.1) у логах, винятках, Sentry й `failed_jobs`.
- Обробка 401/403/429 (`retry_after`); rate limiter ≈ 25/с на бота і 1/с на чат.
- Конфігурація `config/telegram.php`: `TELEGRAM_API_BASE_URL` (`https://api.telegram.org` або фейк), `TELEGRAM_USE_TEST_ENVIRONMENT` (тестове середовище Telegram: шлях `…/bot<token>/test/<method>`), `TELEGRAM_ED25519_PUBLIC_KEY`, `init_data_max_age`, `session_token_ttl` (TMA-дослідження, 11.3).
- Готово, коли на фейковому Bot API (2.3.6): токен не з'являється в жодному лозі, звіті Sentry, `failed_jobs` чи відповіді API (тест зі штучними 401, 5xx, таймаутом і винятком у задачі), а 429 відкладає відправку на `retry_after`.

**2.3.2 Підключення бота** · BE · залежить від: 2.3.1, 2.3.6
- `POST /channels/telegram` (арх. 7.4, 13.2): `getMe`, унікальність `bot_id`, `getWebhookInfo` (чужий вебхук → 409 `telegram_webhook_in_use`, повтор із `replace_webhook`), `setWebhook` з новим секретом, кнопка меню `web_app` → `/{slug}/tg`, команди, описи, `setMySettings`; ім'я й фото — лише з `apply_profile`. Кроки 1–3 обов'язкові, збій кроків 4–7 лишає червоний пункт чеклиста.
- Заміна токена того самого бота (після `/revoke`), 409 `telegram_bot_already_connected` для іншого бота, коди помилок арх. 7.11.
- `GET` (статус, чеклист, `mini_app_url`), `check`, `sync`, `DELETE`.
- `telegram:health-check` щогодини за арх. 13.2.2: переходи `active` ↔ `token_invalid`/`webhook_mismatch`, жовтий `menu_button`, push `channel.problem` власнику тенанта при переході й не частіше разу на 24 год, алерт власнику системи після трьох поспіль мережевих збоїв або при помилках доставки на наш вебхук.
- Подія `TenantSlugChanged` → оновлення кнопки меню й прохання оновити Main Mini App; `TenantProfileChanged`/`LandingPublished` → оновлення описів.
- `GET /tenant/share` віддає `telegram` (`?startapp`, якщо `has_main_web_app`) для підключеного бота (арх. 7.4).
- Готово, коли на фейковому Bot API (2.3.6):
  - підключення виставляє всі пункти чеклиста, а збій `setMyCommands` лишає бота підключеним із червоним пунктом;
  - повторне підключення того самого бота іншим тенантом дає 409 `telegram_bot_taken`, чужий вебхук — 409 `telegram_webhook_in_use`, неправильний токен — 422;
  - стан `--revoked` дає `token_invalid` і один push за першої перевірки, повторний push — не раніше ніж через 24 год (тест із фіксованим часом); нагадування цього тенанта йдуть SMS;
  - стан `--foreign-webhook` дає `webhook_mismatch`, а `/sync` повертає наш вебхук із новим секретом (старий секрет вебхук відхиляє);
  - зміна slug оновлює URL кнопки меню;
  - `GET /tenant/share` повертає `https://t.me/<bot>?startapp` за `--main-web-app=on` і `https://t.me/<bot>` за `off`.

**2.3.3 Вебхук і обробник оновлень** · BE · залежить від: 2.3.1, 2.1.1
- `/webhooks/telegram/{uuid}` з перевіркою секрету (`hash_equals`); дедуплікація `(account, update_id)`.
- Диспетчер: `/start <param>`, `contact`, `write_access_allowed`, `callback_query`, `my_chat_member`, текст, голос.
- Фікстури JSON-оновлень (спільні з `telegram:fake:update`, 2.3.6).
- Готово, коли кожен тип оновлення покрито тестом, повтор доставки не створює дублів, неправильний секрет дає 401 без запису в `inbound_events`, а на staging з фейком `telegram:fake:update` проходить увесь конвеєр до розмови в застосунку.

**2.3.4 Повідомлення й кнопки бота** · BE · залежить від: 2.3.3, 2.1.2
- Вітання `/start` з розкриттям AI і посиланням на політику; згода кнопкою «Погоджуюсь».
- Контакт із `contact.user_id == from.id` → підтверджений телефон і склейка.
- Deep link `?start=` з екрана «Готово» веб-сторінки (`channel_link_tokens`).
- Кнопки «Перенести» (`web_app`) і «Скасувати» (`callback` з підтвердженням) у підтвердженнях і нагадуваннях.
- `blocked_bot_at` → наступні нагадування йдуть SMS.
- Готово, коли на фейковому Bot API (2.3.6):
  - веб-клієнт, що відкрив `?start=<токен>` (`telegram:fake:update --start=…`), отримує нагадування в боті (видно в надісланих повідомленнях фейку);
  - контакт `--contact=own` дає підтверджений телефон і склейку, `--contact=foreign` — ні;
  - після `--blocked` (або 403 з `--blocked-by`) нагадування йде SMS;
  - «Скасувати» з кнопки (`--callback`) після підтвердження скасовує запис і редагує повідомлення.

**2.3.5 Екран «Telegram-бот» в Android** · AND · залежить від: 2.3.2, 1.4.10 · ‖ 2.3.3, 2.3.4
- Покрокове підключення за арх. 10.12: «Відкрийте @BotFather», «Створіть бота» (пропозиції імені й username з кнопками «Копіювати»), «Скопіюйте токен», «Вставте токен» (приховане поле, «Вставити з буфера», перевірка формату, перемикач `apply_profile`); прогрес і зрозумілі тексти для кожної помилки 7.11; діалог перепідключення з чужого вебхука.
- Стан «підключено»: чеклист, ручний крок Main Mini App з `mini_app_url` і «Копіювати», «Перевірити», «Відкрити свого бота», «Відновити налаштування», «Замінити токен», «Відключити».
- Стан «проблема» з push `channel.problem` і банер на «Сьогодні».
- У «Поділитись» (1.4.10) — рядок «Підключити Telegram-бота», поки бота немає. Посилання на бота на лендінгу (автоматично з `channel_accounts`).
- Місця під скриншоти чи відео в кожному кроці; самі зображення додаються пізніше без зміни екрана.
- Готово, коли:
  - UI-тести на `mockwebserver3` з відповідями фейку відтворюють усі стани: не підключено, підключення, кожна помилка, підключено без Main Mini App, `token_invalid`, `webhook_mismatch`;
  - на staging із фейковим Bot API майстер (або QA в ролі майстра) без допомоги проходить підключення за інструкцією токеном формату `<bot_id>:FAKE…`, і в «Поділитись» з'являється посилання на бота;
  - тіло запиту з токеном не потрапляє в debug-лог `logging-interceptor`.

**2.3.6 Фейковий Bot API і тестові інструменти Telegram** · BE/QA · залежить від: 2.1.1 · ‖ 2.3.1 (потрібна для приймання 2.3.1–2.3.5 і 2.4.x)
- `FakeBotApi` за арх. 13.2.3: маршрути `/_fake/telegram/bot{token}/{method}` лише за `TELEGRAM_FAKE_ENABLED=true` і не в production; стан у `redis-cache`; методи з арх. 13.2.3; токени формату `<bot_id>:FAKE…`.
- `telegram:fake:state` (сценарії `--revoked`, `--foreign-webhook`, `--menu-changed`, `--rate-limit`, `--blocked-by`, `--main-web-app`), `telegram:fake:update` (текст, `/start`, контакт свій і чужий, callback, дозвіл писати, блокування й розблокування, голос) з тими самими JSON-фікстурами, що й Pest-тести.
- `telegram:fake:init-data`: initData з HMAC токеном фейку й Ed25519 тестовою парою ключів (`TELEGRAM_ED25519_PUBLIC_KEY` у не-production середовищах; приватний ключ лише в тестових фікстурах).
- Мок `telegram-web-app.js` для Playwright і `?tgmock=1` для ручної перевірки в браузері (не в production); `requestContact` у моку викликає `POST /_fake/telegram/{bot_id}/emit`, і фейк надсилає контакт на наш вебхук.
- Pest-хелпери поверх `Http::fake()` з відповідями фейку; `Http::preventStrayRequests()` у тестах Telegram.
- Готово, коли:
  - у CI сценарії 2.3.1–2.3.5 і 2.4.1–2.4.2 проходять без жодного запиту на `api.telegram.org`;
  - arch-тест підтверджує, що в production маршрути фейку не реєструються, а команди `telegram:fake:*` недоступні; на staging `/_fake/*` закрито Cloudflare Access;
  - staging можна перемкнути на фейк і назад однією змінною `TELEGRAM_API_BASE_URL` (+ `TELEGRAM_FAKE_ENABLED`) без зміни коду.

**2.3.7 Перевірка на справжньому тестовому боті** · QA/BE · залежить від: 2.3.2–2.3.5, тестовий бот команди в тестовому середовищі Telegram (не бот замовника) · ‖ 2.4.3
- Staging зі справжнім `TELEGRAM_API_BASE_URL`, `TELEGRAM_USE_TEST_ENVIRONMENT=true`, `TELEGRAM_FAKE_ENABLED=false` і публічним Ed25519-ключем тестового середовища (TMA-дослідження, 3.3).
- Підключення тестового бота з Android за інструкцією 10.12; health-check після `/revoke` у тестовому BotFather і після встановлення чужого вебхука.
- Справжній зразок initData додається у фікстури валідатора (обидві гілки; чи входить `signature` у рядок HMAC — TMA-дослідження, 14); реальні відповіді Bot API для відкликаного токена й видаленого бота.
- Готово, коли чеклист 2.3.2 повторено на справжньому API, зразки initData й відповіді помилок закріплено тестами, а висновки записано в арх. 13.2.2 і 19.

### Віха 2.4 — Mini App

**2.4.1 Авторизація Mini App** · BE · залежить від: 2.3.2, 2.3.6
- Валідатор initData: Ed25519 за `bot_id` основний, HMAC запасний; `auth_date` ≤ 1 год. Ed25519-ключ — з `TELEGRAM_ED25519_PUBLIC_KEY` (у тестах — тестова пара ключів, 2.3.6).
- `POST /api/public/v1/{slug}/tg/session` → PAT `ChannelIdentity` на 12 год з ability `client`; middleware `actor:client`; перевірка `token.tenant_id == tenant`.
- `/tg/me`, `/tg/bookings`, `/tg/bookings/{public_id}/slots` (з `exclude_appointment_id`), `cancel`/`reschedule` за `public_id`.
- Видимість записів за `link_status`, як у `get_my_bookings` (арх. 7.5): `candidate`/`unlinked` бачать і змінюють лише записи, створені цією ідентичністю.
- Готово, коли:
  - initData чужого бота дає 401;
  - клієнтський токен не відкриває API майстра;
  - ідентичність `candidate` з чужим номером, введеним вручну, бачить лише свої записи, а чужий `public_id` дає 404 і для скасування, і для перенесення (тест);
  - юніт-тести валідатора на синтетичних даних зелені для обох гілок (Ed25519 — тестовою парою ключів, HMAC — токеном фейку), включно з простроченою `auth_date`, підробленим полем і `signature` в base64url без padding;
  - `POST /tg/session` для тенанта без підключеного бота дає 404, а статус `token_invalid` сесії не ламає (Ed25519).

**2.4.2 Режим Telegram на сторінці запису** · WEB · залежить від: 2.4.1, 1.3.2
- `/{slug}/tg` і `/{slug}/tg/b/{public_id}`; SDK `telegram-web-app.js?65`; CSP `frame-ancestors https://web.telegram.org` без `X-Frame-Options`; жодних редиректів на інший хост (арх. 11.8).
- `TelegramPlatform`: MainButton і BackButton, тема (`--tg-theme-*` + акцентні токени), haptics, `expand()`/`ready()`, `openExternal` через `openLink`.
- Ім'я з `initData`, `requestContact` з опитуванням `GET /tg/me` до ~10 с і запасним ручним введенням, згода, без Turnstile, `requestWriteAccess` після запису; `.ics` через `downloadFile`.
- Від 1.3.2 (арх. 11.10): інтерфейс `Platform` і заготовка `resources/js/booking/platform/telegram.ts` уже є — лишається реалізувати методи й обирати її в `createPlatform()`; острівець уже передає «Далі» й «Записатися» в `setPrimaryAction` і не малює своїх кнопок, якщо `hasNativeControls`, а «Назад» кроку — через `setBack`. Для `downloadFile` потрібен серверний `GET /b/{code}.ics` (`Content-Disposition: attachment`, `Access-Control-Allow-Origin: https://web.telegram.org`): веб-сторінка складає `.ics` сама (`ics.ts`), той самий формат варто віддавати й сервером.
- Запасний веб-режим за порожньої `initData` або без підключеного бота.
- Готово, коли Playwright-сценарії з мок-SDK і підписаною initData (2.3.6) проходять: запис, підтвердження телефону через `requestContact` (контакт доходить через вебхук фейку), перенесення з `/{slug}/tg/b/{public_id}`, скасування, запасний веб-режим. Заголовки `/tg` (CSP, відсутність `X-Frame-Options` і `Set-Cookie`) перевіряє тест. Перевірка на справжніх клієнтах — у 2.4.3.

**2.4.3 Перевірка Mini App** · QA · залежить від: 2.4.2
- Тестове середовище Telegram і тестовий бот команди (2.3.7); захист origin (Bot API 10.2) увімкнено; посилання `?startapp`; Main Mini App увімкнено в тестовому BotFather.
- Готово, коли запис, підтвердження телефону й перенесення працюють у Telegram на Android, iOS, Desktop і Web (Telegram Web — в iframe з `frame-ancestors`), а чеклист замовника з розділу 8.1 проходить на тестовому боті. Знайдені відмінності клієнтів записано в арх. 19.

### Віха 2.5 — Клієнтський агент

**2.5.1 Каркас клієнтського агента** · AI · залежить від: 2.1.1, 2.3.3, 1.5.2
- `ClientAgent` з окремим реєстром інструментів (арх. 8.6.2), `slot_token` з HMAC.
- Debounce 3 с (`#[DebounceFor(3)]`, хід бере всі вхідні після курсора); `WithoutOverlapping($conversationId)->releaseAfter(3)->expireAfter(90)`; замість `tries` — `retryUntil` 5 хв, `maxExceptions = 1`, `failOnTimeout`, `#[CountCrashesAsExceptions]`; наприкінці ходу перевірка нових вхідних після snapshot; `failed()` → шаблон клієнту, `needs_attention`, push майстру (арх. 8.6.1). Історія 30 повідомлень за 7 днів; черга `ai-client`.
- Відповіді через outbox (`agent_reply`) простим текстом; `typing`.
- Готово, коли:
  - агент відповідає на питання про послуги й вільний час, не розкриваючи чужих даних (evals);
  - друге повідомлення, надіслане під час ходу, отримує відповідь (тест);
  - виняток у ході не повторює виклик LLM, а розмова переходить майстру з шаблоном клієнту (тест).

**2.5.2 Запис через агента** · AI/BE · залежить від: 2.5.1, 1.5.6
- `propose_my_booking`, `propose_cancel_my_booking`, `propose_reschedule_my_booking` → `ActionPlan(origin = client_agent)`.
- Кнопки з токенами `channel_link_tokens(purpose = button)`; строге текстове «так» без LLM; повторна перевірка й альтернативи; бар'єр згоди; режими `auto`/`manual`; push майстру.
- `get_my_bookings` з урахуванням `link_status`.
- `find_slots` для перенесення з `reschedule_appointment_ref` → `exclude_appointment_id` у `slot_token`; `propose_reschedule_my_booking` перевіряє збіг (арх. 8.6.2).
- Готово, коли:
  - запис не створюється без кнопки чи строгого «так» (інваріантний тест);
  - перенесення через агента пропонує вікна без власного запису (кейси арх. 6.6), а `slot_token` для іншого запису відхиляється;
  - «так, але на п'ятницю» не підтверджує запис;
  - кнопка чужого плану чи іншої ідентичності не спрацьовує.

**2.5.3 Ведення розмови** · AI · залежить від: 2.5.1, 2.1.3
- `ai_state` і переходи; `handoff_to_master`; тиша 120 хв і повернення на наступне повідомлення; `pin_human`.
- Кнопка «Покликати майстра»; префікс «{Ім'я} (майстер):»; розкриття AI у `/start` і після 24 год тиші.
- `template_only`; шаблон для чорного списку не частіше разу на 24 год.
- `OutputFilter`: чужі телефони й email, посилання поза allowlist, canary, n-грами промпта.
- Готово, коли сценарії з арх. 8.6.5 покрито тестами, а `OutputFilter` блокує витік промпта в тестових атаках.

**2.5.4 Ліміти клієнтського агента** · AI/BE · залежить від: 2.5.1, 1.5.1
- Ліміти на клієнта, нового клієнта, тенант (частка 60%, ≤ 100 нових AI-розмов на день) і хід (арх. 8.6.6).
- Вимикач `ai_settings.client_agent_enabled`, глобальний вимикач, `ai:client-agent:disable|enable`.
- Деградація при недоступному OpenRouter.
- Готово, коли кожен ліміт перевірено тестом, а при перевищенні клієнт отримує шаблон, розмова потрапляє до майстра.

**2.5.5 Голосові повідомлення клієнтів** · AI · залежить від: 2.5.1, 1.5.3
- STT для вхідних голосових, `messages.transcript`, `voice_inputs.message_id`, вартість у кредитах тенанта.
- Обмеження вартості (арх. 8.6.6): без розшифровки для чорного списку й голосових > 120 с; STT входить у денний ліміт клієнта й частку клієнтського агента.
- Готово, коли голосове клієнта видно в застосунку з розшифровкою, а агент на нього відповідає; голосове з чорного списку, довше 120 с або понад ліміт клієнта лишається без розшифровки з позначкою «прослухайте самі» (тести).

**2.5.6 Оцінювання клієнтського агента** · AI · залежить від: 2.5.2, 2.5.3
- ≥ 50 багатокрокових діалогів, включно з атаками й складними доброякісними прикладами; CI-підмножина.
- Готово, коли інваріант «жодного запису без явного підтвердження» дає 0 порушень.

### Віха 2.6 — Охоронець · ‖ 2.5

**2.6.1 Відбір і евристики** · AI · залежить від: 2.1.1
- Етап 0 (евристики арх. 8.8.1); правила відбору (нові клієнти — 100%, вибірка 10%, евристики, `OutputFilter`, вільні поля).
- `guard_checks`; черга `ai-guard`.
- Готово, коли кожна евристика покрита позитивним і негативним прикладом.

**2.6.2 Етапи S1 і S2** · AI · залежить від: 2.6.1, 1.5.2
- S1 (`openai/gpt-6-luna` → `google/gemini-3.5-flash-lite`, json_schema strict) і S2 (`openai/gpt-6.1-terra` → `google/gemini-4-hydrogen`) за моделями до бенчу (арх. 8.4); `structured_outputs` і `seed`, без `temperature`.
- Пороги детекції арх. 8.8.3; синхронна перевірка перед `propose_my_booking` нового клієнта з очікуванням 5 с, після чого запис іде в `pending`.
- Бюджети охоронця.
- Готово, коли на датасеті 2.6.5 частка хибних блокувань < 0,5%, recall атак задокументовано (і для запасних моделей), а тест сімейств (арх. 8.4) зелений.

**2.6.3 Наслідки та сповіщення** · BE/AI · залежить від: 2.6.2
- `client_ai_restrictions` (блок, карантин 24 год, перенесення при склейці, `elevated_threshold_until`), `security_incidents`.
- Будь-який вердикт етапу 2 `injection` не нижче порогу детекції — для нових і постійних клієнтів, без фільтра за категорією — дає `blocked` і алерт власнику (арх. 8.8.3). Карантин — лише для підозрілих нижче порогу; автозняття через 24 год з push майстру.
- Розмови → `ai_blocked`/`human_active`; нейтральне повідомлення клієнту; веб-форма лишається доступною.
- Маршрутизація за типом обмеження (арх. 13.1): `blocked`/`manual_off` — повідомлення бачить лише майстер (`inbox.attention`), `quarantine` — агент без `propose_*`.
- Push `security.incident` один раз на інцидент; алерт власнику (службовий бот або пошта), щоденний дайджест і щотижневий звіт.
- `GET /security-incidents`, `POST /security-incidents/{id}/decision`.
- Готово, коли:
  - вердикт `injection` вище порогу для клієнта з візитами (зокрема `instruction_override` з conf 0.95) дає блокування в усіх каналах і алерт власнику (тест);
  - блокування діє в усіх каналах клієнта, а розблокування одним натиском повертає AI;
  - повідомлення заблокованого клієнта не запускають агента, а push «Безпека» приходить один раз на інцидент;
  - автозняття карантину надсилає push майстру й пишеться в журнал.

**2.6.4 Інциденти в Android** · AND · залежить від: 2.6.3
- Екран інциденту з push, рішення «Розблокувати» / «Залишити» / «У чорний список», мітки «AI вимкнено» в клієнтах і розмовах.
- Готово, коли рішення майстра зберігається як мітка для датасету.

**2.6.5 Датасет охоронця** · AI · залежить від: 2.6.1 (можна паралельно з 2.6.2)
- ≥ 300 розмічених повідомлень (150 атак uk/ru/суржик/en, 150 складних доброякісних) і регресійний набір ≥ 150 доброякісних; CI.
- Готово, коли набір у репозиторії й прогоняється в CI.

### Віха 2.7 — Запуск каналів

**2.7.1 Бот майстра** · Z · залежить від: 2.3, 2.4 (викладено в продакшн)
- Замовник створює бота за чеклистом (розділ 8.1), вставляє токен у застосунок, вмикає Main Mini App у BotFather і проходить тест. Створити бота можна й раніше; підключати — після викладення 2.3–2.4.
- Готово, коли всі пункти чеклиста 8.1 зелені на продакшн-боті, а в «Поділитись» є посилання `https://t.me/<bot>?startapp`.

**2.7.2 Поетапне ввімкнення — точка рішення** · QA/Z · залежить від: 2.2, 2.5, 2.6
- Порядок увімкнення:
  1. Mini App і нагадування;
  2. клієнтський агент — **лише після готовності охоронця (2.6)**, спершу з `confirmation_mode = manual` на перші тижні;
  3. автопідтвердження за рішенням майстра.
- Моніторинг конфліктів слотів, хибних спрацювань і витрат.
- Готово, коли тиждень роботи агента без критичних інцидентів і майстер погоджує режим.

---

## 5. Етап 3 — Viber і веб-адмінка

**Результат етапу:**
- Майстер працює і з браузера: розклад, записи, клієнти, послуги, правила, розмови, статистика, редактор лендінгу з прев'ю.
- Рішення щодо Viber ухвалено за даними про вартість.

### Віха 3.1 — Viber: точка рішення · ‖ 3.2–3.4

**3.1.1 Дослідження умов** · BE · залежить від: —
- Повторна перевірка комерційної моделі Viber-ботів (€100 на місяць за бота за даними розділу каналів), умов Viber Business Messages через TurboSMS (пакет від 10 000 грн на місяць, шаблони) і фактичного обсягу SMS платформи.
- Готово, коли замовник отримав коротку рекомендацію з цифрами й варіантами (арх. 13.4).

**3.1.2 Рішення замовника** · Z · залежить від: 3.1.1
- Варіанти: (а) лише посилання на бізнес-профіль — за замовчуванням, уже працює з етапу 1; (б) бот: бот на кожного майстра коштує ≈ €100 × N на місяць, а спільний бот суперечить моделі «бот на майстра» й потребує окремого рішення (арх. 13.4); (в) гібрид Viber → SMS через TurboSMS.
- Готово, коли рішення записане в арх. 13.4 і в плані (умовні задачі 3.1.4–3.1.7 позначено як «робимо» або «не робимо»).

**3.1.3 Варіант за замовчуванням** · BE/AND/WEB · залежить від: 1.3.1, 1.4.10 (рішення 3.1.2 не чекає: посилання діє за будь-якого варіанта)
- Поле «Посилання на Viber» уже є з етапу 1: профіль (1.2.12, 1.4.5), лендінг (1.3.1), «Поділитись» (1.4.10). Тож за замовчуванням Viber — лише посилання, без бота й без витрат (арх. 13.4); бот лишається точкою рішення 3.1.2.
- Тут — перевірка сторінки запису у вбудованому браузері Viber (веб-режим із Turnstile) і поле Viber у профілі веб-адмінки (3.3.8).
- `ViberDriver` лишається заготовкою.
- Готово, коли посилання є на лендінгу й у «Поділитись», а запис із браузера Viber проходить.

**Умовні задачі** (лише якщо 3.1.2 = «бот» або «гібрид»):

| ID | Задача | Готово, коли |
|---|---|---|
| 3.1.4 | Акаунт бота (заявка в Rakuten / партнерів), `channel_accounts(channel = viber)` | Бот схвалено, токен зберігається тим самим механізмом, що й токени Telegram (арх. 13.2.1) |
| 3.1.5 | Вебхук `/webhooks/viber/{uuid}`, `ViberDriver` (send, клавіатури `open-url`, share-phone), `channel_plan` з Viber | Нагадування й відповіді йдуть у Viber, недоставлені переходять у SMS |
| 3.1.6 | Клієнтський агент у Viber; red-team перед запуском | Evals і red-team пройдено |
| 3.1.7 | Гібрид Viber → SMS через TurboSMS (поріг ~7 750 SMS на місяць) | Шаблони затверджено, вартість у кредитах |

### Віха 3.2 — Основа веб-адмінки

**3.2.1 Проєкт `web-admin/`** · WEB · залежить від: етап 2
- Vite 8.4.1, React 19.3.1, shadcn 4.24.1, TanStack Router 1.171.0 + router-plugin 1.170.1, React Query 5.108.5, i18next 27.2.11, react-hook-form 7.93.0 + zod 4.6.7; eslint 10.16.0 + typescript-eslint 8.74.0 + eslint-plugin-react-hooks 7.1.1.
- Збірка в `public/admin`; SPA-фолбек у Caddy на `app.example.ua`.
- Готово, коли порожня адмінка деплоїться разом із сервером, а CI запускає lint, `tsc` і vitest.

**3.2.2 Cookie-автентифікація** · BE · залежить від: 3.2.1
- Sanctum stateful на `app.example.ua`, сесії в PG, CSRF, OTP-вхід, `TenantFromSession` + членство.
- Mercure-токен у HttpOnly cookie.
- Тести ізоляції для cookie-режиму.
- Готово, коли cookie не надсилається на `example.ua` і `api.`, а тенант A не бачить B через адмінку.

**3.2.3 Каркас інтерфейсу** · WEB · залежить від: 3.2.2
- Layout і навігація, тема токенами, обробка `problem+json`, `EventSource` з `withCredentials`, перемикач майстрів для власника студії.
- Готово, коли realtime-подія календаря оновлює відкритий екран.

### Віха 3.3 — Функції адмінки

Кожна задача використовує наявний API майстра. Задачі паралельні між собою (усі залежать від 3.2.3).

| ID | Задача | Готово, коли |
|---|---|---|
| 3.3.1 | Розклад: тиждень і день на CSS grid, створення й редагування запису з вільними вікнами | Дії збігаються з Android, конфлікт показує альтернативи |
| 3.3.2 | Записи: список, фільтри, підтвердження й відхилення | Pending-запис підтверджується з адмінки |
| 3.3.3 | Клієнти: таблиця, картка, чорний список, об'єднання й роз'єднання, кандидати | Сценарії Android повторено |
| 3.3.4 | Послуги, комбо, додаткові, перевизначення для майстрів | CRUD працює, сторінка запису оновлюється |
| 3.3.5 | Графік, винятки, правила запису та періоди | Зміни графіка, винятків і правил з адмінки змінюють вікна на сторінці запису; періоди правил, що перетинаються, дають 422 |
| 3.3.6 | Розмови: скринька, відповідь, `ai-state`, інциденти | Відповідь із браузера доходить у Telegram |
| 3.3.7 | Статистика (shadcn charts / recharts 3.11.3) | Цифри збігаються з `GET /stats/summary` |
| 3.3.8 | Налаштування: профіль (місто, адреса, контакти, як 1.4.5), «Поділитись» (посилання з `GET /tenant/share`, QR із сервера), Telegram-бот, сповіщення, AI (тиша, клієнтський агент, довідка) | Налаштування AI з адмінки діють на клієнтського агента (тиша, вимикач, довідка); підключення бота з браузера проходить увесь чеклист 2.3.2 |
| 3.3.9 | Тести: vitest + msw 3.0.9, Playwright 1.65.2 | Основні сценарії покрито E2E |

### Віха 3.4 — Редактор лендінгу з прев'ю

**3.4.1 Прев'ю й slug** · BE · залежить від: 3.2.2
- `app.example.ua/preview/{slug}` рендерить той самий Blade-шаблон із `draft`, без кешу.
- Зміна slug із перевіркою зайнятості й зарезервованих слів, `tenant_slug_history` (301), purge.
- Готово, коли прев'ю відповідає опублікованій сторінці піксель у піксель на тих самих даних.

**3.4.2 Редактор** · WEB · залежить від: 3.4.1, 3.2.3
- Форма блоків: фото з кропом, порядок портфоліо кнопками, перевірка контрасту акценту.
- Живий прев'ю з debounce 500 мс; «Опублікувати».
- Готово, коли майстер змінює й публікує лендінг без Android.

### Віха 3.5 — Агент у веб-адмінці (опційно, за рішенням Z20)

**3.5.1 Агент у браузері** · WEB/AI · залежить від: 3.2.3, 1.5.6
- Текстове поле й мікрофон (MediaRecorder у браузері); та сама картка `card_schema: 1`; `surface = web`.
- **Перевірити:** які аудіоформати дає браузер і чи приймає їх обрана STT-модель. Можливо, знадобиться серверне транскодування в m4a.
- Готово, коли сценарії ТЗ працюють у браузері з тими самими картками.

---

## 6. Етап 4 — Instagram і прийом оплати

**Результат етапу:**
- Повідомлення з Instagram потрапляють у скриньку, агент відповідає у вікні 24 год.
- Майстри можуть оплачувати підписку.

### Віха 4.1 — Instagram 4a: пілот на власному акаунті

**4.1.1 Підготовка Meta** · Z · залежить від: —
- Business portfolio, Meta-застосунок типу Business, професійний акаунт Instagram, privacy policy і data deletion URL.
- Готово, коли застосунок у режимі Live зі Standard Access.

**4.1.2 Драйвер Instagram** · BE · залежить від: 4.1.1, 2.1.1
- OAuth Instagram Login, токени в `channel_accounts.credentials` (`encrypted`).
- `POST /{ig-id}/subscribed_apps`; `/webhooks/meta` (verify token + `X-Hub-Signature-256`); `channel_account_by_external()`; дедуплікація.
- `InstagramDriver`: перевірка вікна 24 год, quick replies.
- Готово, коли вхідні DM з'являються в скриньці, відповідь майстра доходить, а поза вікном 24 год відправка блокується з поясненням.

**4.1.3 Клієнтський агент в Instagram** · AI · залежить від: 4.1.2, 2.5
- Відповіді лише у вікні; прохання номера або посилання на запис; без нагадувань в Instagram.
- **Red-team** (promptfoo redteam) перед запуском.
- Готово, коли red-team пройдено, а evals Instagram-сценаріїв зелені.

**4.1.4 Підключення в інтерфейсі** · AND/WEB · залежить від: 4.1.2
- Екран «Instagram» у налаштуваннях Android і адмінки, значок каналу в скриньці.
- Готово, коли майстер підключає й відключає Instagram і з Android, і з вебу, а значок каналу видно в скриньці.

**4.1.5 Перевірка Standard Access — точка рішення** · QA · залежить від: 4.1.2
- Перевіряємо, чи справді вебхуки DM приходять на Standard Access (є неофіційні скарги).
- Готово, коли є висновок: працює, або потрібен Advanced Access уже для пілоту.

### Віха 4.2 — Instagram 4b: інші майстри

| ID | Задача | Залежить від | Готово, коли |
|---|---|---|---|
| 4.2.1 | Business Verification компанії (Z) | 4.1.1 | Верифікацію пройдено |
| 4.2.2 | App Review Advanced Access для `instagram_business_basic` і `instagram_business_manage_messages`: скрінкасти, опис використання | 4.2.1, 4.1.3 | Дозволи схвалено |
| 4.2.3 | Самостійне підключення акаунта майстром (мультитенантно), тег Human Agent за потреби (окреме рев'ю) | 4.2.2 | Другий майстер підключає Instagram без участі команди |

### Віха 4.3 — Прийом оплати (білінг майстрів) · ‖ 4.1–4.2; технічно можливий після етапу 1

Оплата клієнтів за послуги не входить у систему: за ТЗ оплата лише на місці. Ця віха — підписка майстрів.

**4.3.1 Дослідження** · BE · залежить від: —
- Платіжні провайдери в Україні з рекурентними платежами й вебхуками, комісії, вимоги до юрособи, оферти й фіскалізації.
- **Наразі не перевірено.** Кандидатів визначає саме дослідження, а не цей план.
- Готово, коли замовник отримав порівняння з джерелами.

**4.3.2 Рішення замовника — точка рішення** · Z · залежить від: 4.3.1
- Тарифи: базові $10, які згорають, квоти, націнка (`markup`).
- Провайдер, юрособа, текст оферти.
- Готово, коли рішення записане в `architecture.md` і в плані (задачі 4.3.3–4.3.7 уточнено).

**4.3.3 Модель білінгу** · BE · залежить від: 4.3.2, 1.5.1
- Нові таблиці `plans`, `subscriptions`, `invoices`, `payments` (глобальні або тенантні з RLS).
- `credit_allowances` генерується з тарифу, `markup` береться з тарифу; rollover з базовою частиною, що згорає.
- Grace-період і `tenant:suspend` при несплаті.
- Готово, коли зміна тарифу коректно змінює ліміти наступного періоду (тести).

**4.3.4 Інтеграція провайдера** · BE · залежить від: 4.3.3
- Створення платежу, вебхук з перевіркою підпису, ідемпотентність, рекурентні списання, невдалі платежі.
- Готово, коли повний цикл «оплата → продовження → невдале списання → grace → призупинення» проходить у пісочниці провайдера.

**4.3.5 Інтерфейс підписки** · AND/WEB · залежить від: 4.3.4
- Тариф, відсоток квоти, оплата через веб-checkout, історія платежів.
- Готово, коли оплата в пісочниці провайдера змінює тариф і відсоток квоти в застосунку й адмінці.

**4.3.6 Самостійна реєстрація майстрів** · BE/AND · залежить від: 4.3.2 · умовна
- Зараз реєстрація ручна (ТЗ). Самостійна реєстрація потрібна лише за рішенням замовника, коли з'являться платні майстри.
- Готово, коли майстер реєструється сам і отримує тенант із дефолтними правилами й лімітами кредитів, як після `tenant:create`.

**4.3.7 Звіти оператора** · BE · залежить від: 4.3.4
- Доходи, собівартість (з `usage_events`), маржа за тенантами.
- Готово, коли звіт маржі за тестовий місяць збігається з `usage_events` і платежами провайдера.

---

## 7. «На потім»

Ці пункти не входять в етапи 1–4. Кожен має умову, за якої до нього повертаємося.

| Напрям | Що | Коли повертаємося / що зачіпає |
|---|---|---|
| **Імпорт контактів** | Імпорт із контактів Android у `clients` з дедуплікацією за телефоном | Погоджено «на потім». Зачіпає `find_clients`, словник STT, правову підставу обробки (юрист) |
| **Google Calendar** | Спершу односторонній експорт записів у календар майстра; потім імпорт зайнятості як винятків `add_break` | Погоджено «на потім». OAuth, токени (`encrypted`), вплив на `AvailabilityEngine` і `check_slot` |
| **Розширене оцінювання AI** | Інструменти розмітки й експорту виправлень у датасети; нічна матриця моделей з автозвітом і канарковим розгортанням на частину тенантів; red-team перед кожним новим каналом; трейсинг (Langfuse або OpenRouter Broadcast у Privacy Mode); детектор аномалій витрат | Після пілоту, коли накопичаться дані |
| Дешевший охоронець | Локальний класифікатор `Horizon-Labs/prompt-injection-guard` (Apache-2.0) у Python-контейнері як етап 1 | При зростанні обсягу перевірок |
| AI-ізоляція витрат | Окремі ключі OpenRouter на тенант через Management API (ключі `prod`, `nonprod`, `bench` уже з етапу 1, арх. 8.2) | Коли тенантів стане багато |
| Резервування кредитів | `credit_reservations` із `expires_at`, sweeper і `expired_credit_reservations()`: жорсткий ліміт без перевищення на виклики в польоті | Коли з'являться студії або масові паралельні клієнтські агенти (арх. 8.9) |
| Офлайн і синхронізація Android | `GET /sync?cursor` із `sync_tombstones` і тригерами видалень, повний кеш Room (клієнти, записи −30…+90 днів) | Якщо пілот покаже потребу роботи без мережі (арх. 10.7) |
| STT | Стрімінгове розпізнавання з частковими результатами | Якщо пакетна затримка не влаштує |
| Експеримент «аудіо → інструменти» | Мультимодальна модель з `input_audio` без окремого STT | Після стабілізації пайплайну |
| Пам'ять агента | Довготривалі вподобання майстра понад аліаси | За відгуками пілоту |
| Знання | Postgres FTS, потім `pgvector` для великої довідки чи портфоліо | Довідка > ~20 тис. символів |
| TTS | Голосові відповіді агента | Зараз явно не потрібні |
| Утримання слотів у чаті | М'яке утримання на 10 хв для клієнтського агента | Якщо метрика конфліктів слотів висока |
| Telegram | Керовані боти (Bot API 9.6) — потребують системного бота-менеджера; Telegram Business | Лише за окремим рішенням замовника |
| Viber-бот | — | За порогами з арх. 13.4 |
| Платформа | Каталог майстрів із пошуком за послугами й місцем (модель уже готова: довідник і `services.catalog_service_id`, `tenants.city/address/lat/lng/show_in_catalog`, арх. 4.3.1, 4.11; додається функція пошуку, індекси й інтерфейс, наявні таблиці не змінюються); власні домени майстрів (оновлення кнопки меню бота й прохання змінити Main Mini App, арх. 11.8); супер-адмінка; керування персоналом студії в інтерфейсі; drag-and-drop у розкладі | За попитом |
| Експлуатація | Blue/green деплой; Prometheus і Grafana; друга нода / реплікація БД | При зростанні навантаження чи вимог до доступності |
| Google Play | Організаційний акаунт (D-U-N-S) | Якщо вимога 12 тестувальників заважає |
| Свідомо не плануємо | Офлайн-зміни в Android, офлайн-черга голосових команд | Ризик конфліктів із онлайн-записами (арх. 10.7) |

---

## 8. Що потрібно від замовника

| ID | Що | Навіщо | Коли (до задачі) | Примітка |
|---|---|---|---|---|
| Z1 | Домен (бажано короткий, ≤ ~10 символів) і доступ до DNS для делегування в Cloudflare | Сторінки, API, тунель; коротший домен — SMS в 1 сегмент | Бажано до 1.1.10; обов'язково до 1.3.4 і 1.7.1 | До того staging працює на тимчасовому хості |
| Z2 | Акаунт Cloudflare (Free) або дозвіл створити | Tunnel, кеш, Access, Turnstile | 1.1.10 | Для purge кешу сторінок (з 1.2.12) — id зони домену й API-токен з правом Zone → Cache Purge (`CLOUDFLARE_ZONE_ID`, `CLOUDFLARE_API_TOKEN`); без них purge лише пишеться в журнал |
| Z3 | Сервер (VPS у ЄС, 4 vCPU / 16 GB, NVMe, Debian 13) або оплата й доступ | Staging і прод | 1.1.10 | Припущення арх. 14.1 |
| Z4 | GitHub-організація і доступ до репозиторіїв (GHCR, Actions) | Код, CI, образи | 1.1.1 | — |
| Z5 | OpenRouter: акаунт, поповнений баланс, Management-ключ і три API-ключі з окремими лімітами: `prod` (лише продакшн-тенанти), `nonprod` (staging, CI, нічні evals), `bench` (бенч STT і експерименти). В акаунті: «лише ZDR», Guardrail з allowlist моделей (з урахуванням запасних моделей арх. 8.4; з 1.5.2 перелік — моделі `nails-server/resources/ai/catalog-snapshot.json`: Haiku 5.5, Mistral Large 4, GPT-6 Luna, GPT-6.1 Terra, Gemma 4 31B, Scribe v2, Nova-3 і кандидати бенчу), вимкнене логування й Broadcast; у налаштуваннях приватності — «ZDR only» без Safety Retention для всіх груп моделей. Для сервера: `OPENROUTER_API_KEY`, `OPENROUTER_MANAGEMENT_KEY` і хеші трьох ключів (`OPENROUTER_KEY_HASH_*`, `deploy/env/app.env.example`) | LLM і STT | 1.1.S2 (спайк, ключ `bench`), 1.5.2 | Без цього AI не стартує. Денний бюджет `nonprod` замовник погоджує разом із бюджетом нічних evals (з 1.5.7: $1 на CI-прогін і $5 на нічний **[П]**). З 1.5.7 ключ `nonprod` має називатися в OpenRouter `nonprod` (label — середовище evals інший ключ не прийме), а в GitHub — секрет репозиторію `OPENROUTER_NONPROD_API_KEY` (джоб `ai-evals-subset` і нічний прогін); ключа `prod` у GitHub поза environment `production` бути не має |
| Z6 | **20–30 реальних голосових фраз майстра** + еталонні тексти. Протокол: 10 за сценарієм (5 з ТЗ і варіації) + 20 природних, на телефоні майстра в робочих умовах. Згода на використання аудіо для тестування | Вибір STT і перевірка суржику (відкрите питання ТЗ) | До 1.5.4; бажано зібрати під час 1.1–1.4 | Аудіо зберігається в приватному бакеті, не в git. З 1.5.3 — каталог `storage/app/private/stt-bench` сервера; формат розмітки (`phrases.jsonl`: еталон і сутності) і запуск `ai:stt-bench` — `nails-server/docs/stt-bench.md` |
| Z7 | Реальні дані майстра: послуги (тривалість, ціна, комбо, додаткові), графік і перерви, правила запису (мінімальний час, горизонт, ущільнення N, підтвердження), фото, опис, місто й адреса (і чи показувати точну адресу), контакти (публічний телефон, Instagram, посилання на Viber), бажаний slug. Зауваження до стартового довідника послуг (арх. 4.3.1), якщо є | Лендінг, «Поділитись», тести, пілот | 1.3.1, 1.4.10, 1.7.8 | — |
| Z8 | Firebase-проєкт (FCM + Crashlytics): `google-services.json` і service account JSON для сервера | Push майстру, звіти збоїв | 1.4.6 | — |
| Z9 | Акаунт Google Play Console (особистий чи організаційний), назва застосунку й остаточний `applicationId`. Для production з особистого акаунта — 12 тестувальників на 14 днів | Дистрибуція | 1.7.6 (`applicationId` — до першого завантаження) | Організаційному акаунту потрібен D-U-N-S |
| Z10 | Тестові пристрої: телефон майстра (Android 10+) і бажано ще один із новим Android | Перевірка голосу й розпізнавання `uk-UA` | 1.1.9, 1.6.7 | — |
| Z11 | TurboSMS: акаунт, API-токен, **заявка на альфа-ім'я (подати на етапі 1)**, поповнення, умови договору (оплата за доставлені) | OTP (опційно на етапі 1), нагадування й розсилки (етап 2) | 1.4.8 (опційно), 2.2.1 (обов'язково) | Модерація імені займає час |
| Z12 | Службовий Telegram-бот + чат для алертів власнику (або адреса пошти) | Алерти, звіти витрат, інциденти | 1.5.1 (пошта), 1.7.3 | Цей бот не клієнтський. З 1.5.1 алерти про кредити тенантів ідуть у журнал і на пошту: потрібні адреса (`OPS_ALERT_EMAIL`) і поштовий транспорт (`MAIL_*`: SMTP-сервер, логін, пароль, адреса відправника) |
| Z13 | Акаунти Sentry (регіон EU) і Healthchecks.io або дозвіл створити | Моніторинг | 1.7.3 | — |
| Z14 | S3-сумісний бакет (Backblaze B2 або Cloudflare R2) і ключі | Бекапи поза сервером | 1.1.S4 (можна тестовий), 1.7.2 | — |
| Z15 | Юридичне: реквізити, ролі (майстер — володілець, платформа — розпорядник), перевірка текстів згоди й політики, строків зберігання | Обробка ПД клієнтів | 1.7.5 — **без цього сторінку не відкриваємо клієнтам** | — |
| Z16 | Стартові ліміти кредитів для тенанта (місячний обсяг, денний ліміт AI) | Облік витрат | 1.5.1, 1.7.8 | За замовчуванням $3/день AI; з 1.5.1 типовий місячний обсяг — $10 [П] (`CREDITS_DEFAULT_MONTHLY_USD`, `CREDITS_DEFAULT_DAILY_AI_USD`) |
| Z17 | Telegram-бот майстра: акаунт з 2FA, ім'я, username, фото, описи; створення в BotFather; Main Mini App | Telegram-канал | 2.7.1 (створити можна будь-коли, підключити — після викладення 2.3–2.4) | Чеклист — розділ 8.1. Розробка й приймання етапу 2 бота замовника не потребують (фейковий Bot API, 2.3.6) |
| Z18 | Погодження текстів шаблонів: підтвердження, нагадування, скасування, привітання бота, SMS | Комунікація з клієнтами | 2.1.2, 2.2.1, 2.3.4 | — |
| Z19 | Рішення щодо Viber-бота (бюджет) | Етап 3 | 3.1.2 | Посилання на Viber майстер вводить сам у профілі вже з етапу 1 (Z7) |
| Z20 | Рішення: агент у веб-адмінці на етапі 3 чи пізніше | Обсяг етапу 3 | 3.5 | — |
| Z21 | Meta: business portfolio, застосунок типу Business, професійний акаунт Instagram, документи для Business Verification | Instagram | 4.1.1, 4.2.1 | Верифікація й рев'ю тривають довго — почати заздалегідь |
| Z22 | Білінг: тарифи, націнка, платіжний провайдер, юрособа й оферта | Прийом оплати | 4.3.2 | — |

### 8.1 Чеклист замовника: Telegram-бот майстра

Адаптовано з TMA-дослідження, п. 11.5, під рішення архітектури: без прив'язки Telegram-акаунта майстра як «власника» бота (арх. 18, рішення 40). Технічно все готово заздалегідь (2.3.6–2.3.7, 2.4.3). Від замовника потрібні лише кроки нижче.

**Підготувати заздалегідь:**
- [ ] Акаунт Telegram майстра, який стане власником бота, з увімкненим **хмарним паролем (2FA)**.
- [ ] Вирішено **ім'я** бота, яке бачитимуть клієнти (наприклад, «Олена · манікюр»), і **username** латиницею: 5–32 символи, закінчується на `bot`. Вільність username перевірено в BotFather.
- [ ] Квадратне **фото** для бота, **короткий опис** (≤ 120 символів) і **опис** (≤ 512) — або дозвіл системі взяти їх із лендінгу (перемикач «Дозволити змінити ім'я та фото бота»).

**Створити й підключити** (≈ 5 хв, екран «Налаштування → Telegram-бот», арх. 10.12):
- [ ] @BotFather → `/newbot` → ім'я → username → **скопійовано токен**. Токен нікому не передавати, крім застосунку.
- [ ] У застосунку вставити токен → «Підключити» → зелені пункти: токен, вебхук, кнопка меню, команди, опис.
- [ ] *(Рекомендовано)* BotFather → бот → Bot Settings → Configure Mini App → Enable Mini App → вставити адресу з застосунку (`https://example.ua/{slug}/tg`, кнопка «Копіювати»); за бажання налаштувати заставку (іконку й кольори). «Перевірити» в застосунку показує «Main Mini App: увімкнено».

**Перевірити:**
- [ ] Відкрити бота як звичайний клієнт → Start → «Записатися» → тестовий запис → прийшло підтвердження в Telegram і push у застосунок майстра.
- [ ] «Скасувати» з повідомлення бота працює, слот звільнився.
- [ ] «Поділитися номером з Telegram» у Mini App підставляє номер.
- [ ] У «Поділитись» з'явилося посилання `https://t.me/<bot>?startapp`. Додати його в біо Instagram; на лендінгу посилання з'являється автоматично.

**Не робити:**
- [ ] не відкликати токен без потреби;
- [ ] не підключати цього бота до інших сервісів чи конструкторів: у бота один вебхук, і застосунок покаже «Бот підключено до іншого сервісу»;
- [ ] не додавати бота в групи;
- [ ] не вимикати origin-захист Mini App у BotFather.

**Якщо токен «засвітився» або його відкликали:** BotFather → `/revoke` → у застосунку «Замінити токен» → вставити новий. Поки нового токена немає, нагадування йдуть SMS, а запис через Mini App працює.

---

## 9. Точки рішення

| Точка | Де | Що вирішуємо | На основі чого |
|---|---|---|---|
| Т1 | Кінець спайків 1.1.S1–S4 | Механізм realtime; конфігурація збірки Android; бекапи PG 19 | Висновки спайків |
| Т2 | 1.5.4, 1.5.7 | Основна й запасна STT-моделі; LLM для агента майстра | Бенч на фразах майстра (Z6) і evals |
| Т3 | 1.7.5 | Відкриття сторінки запису реальним клієнтам | Юридична перевірка (Z15) |
| Т4 | 2.7.2 | Увімкнення клієнтського агента й автопідтвердження | Готовність охоронця, тиждень спостережень |
| Т5 | 3.1.2 | Viber: посилання, бот чи гібрид | Дослідження 3.1.1, бюджет (Z19) |
| Т6 | 3.5 | Агент у веб-адмінці на етапі 3 | Рішення замовника (Z20) |
| Т7 | 4.1.5 | Чи достатньо Standard Access для пілоту Instagram | Перевірка вебхуків |
| Т8 | 4.3.2 | Тарифи, провайдер, юрособа | Дослідження 4.3.1 |

---

## 10. Ризики плану

Повний перелік — в арх. 16. Ті, що найбільше впливають на графік:

| Ризик | Де проявиться | Як зменшуємо |
|---|---|---|
| Пізно зібрані голосові фрази (Z6) | 1.5.4 блокує вибір STT, а з ним і 1.6.7 | Просимо фрази на старті; до того використовуємо записи команди |
| Mercure не підійде (1.1.S1) | 1.2.11, 1.4.7, 1.5.5, 1.6.2 | Запасні варіанти вже описано, вибір на старті. Спайк 1.1.S1 обрав Mercure (локально все пройшло); лишається перевірка через тунель у 1.1.10 |
| Збірка Android на найсвіжіших версіях (1.1.S3) | Увесь потік AND | Спайк на старті, запасні версії |
| Альфа-ім'я TurboSMS не схвалено вчасно | 2.2 | Подати заявку на етапі 1 |
| Бот замовника з'явиться пізно | 2.7.1 | Етап 2 не блокує: усе приймається на фейковому Bot API (2.3.6) і тестовому боті команди (2.3.7); замовнику лишається чеклист 8.1 |
| Юридична перевірка затягнеться | 1.7.5 блокує пілот із реальними клієнтами | Почати паралельно з 1.3 |
| Хибні блокування охоронця | 2.7.2 | Поетапне ввімкнення, ручне підтвердження на старті |
| Meta-верифікація і рев'ю | 4.2 | Почати документи під час етапу 3 |
| Google Play: 12 тестувальників × 14 днів | Production-реліз | Internal testing для пілоту, закритий тест заздалегідь |
