# nails-server

Серверна частина SaaS для майстрів манікюру: API майстра й публічний API, публічні сторінки запису,
черги та планувальник, згодом веб-адмінка. Модульний моноліт на Laravel 13.45.0 + Octane 2.26.0
на FrankenPHP 1.14.1 (PHP 8.5.13), PostgreSQL 19.0, два Redis 8.12.1, Horizon 5.52.0.

Документи проєкту лежать поза репозиторієм: архітектура (`docs/architecture.md`), план
(`docs/implementation-plan.md`), ТЗ (`specification.md`). Посилання «арх. N» у коментарях
ведуть на розділи архітектури.

## Вимоги

Потрібні лише Docker Engine і Docker Compose v2.24+ (теги `!override`/`!reset`). PHP, Composer і Node
локально не потрібні: усе працює в контейнерах.

## Локальна розробка

```sh
cd deploy
docker compose -f compose.yaml -f compose.dev.yaml up
```

- Перший старт збирає образ `nails-server-dev:local` (stage `dev`) і образ PostgreSQL з pgBackRest.
  Одноразовий сервіс `setup` ставить залежності Composer і npm у робочу копію, збирає фронтенд у `public/build`,
  якщо збірки ще немає (без неї `/{slug}/book` падає на manifest Vite), створює `.env`
  з `APP_KEY`, проганяє міграції в робочу БД `nails` і тестову `nails_test` і готує демо-кабінет
  (`demo:seed --appointments`, ідемпотентно). Після змін острівця збірку оновлюють вручну (розділ «Сторінка запису»).
- **Тестовий акаунт** (ТЗ, арх. 14.7): тенант `demo` (соло) з власником **+380501234567**, 4 послугами, графіком пн–пт
  09:00–18:00, записами о 09:30, 12:00 і 17:00 на три найближчі робочі дні (15:00 лишається вільною) і минулими
  виконаними візитами клієнток (Олена Демо — два, Ірина Демо, Надія Демо — лише минулий візит); сторінка запису —
  <http://localhost:8080/demo/book>.
  Вхід у застосунок — номером `0501234567` і **постійним кодом `000000`** (`LOCAL_LOGIN_PHONE`, `LOCAL_LOGIN_CODE`
  у `deploy/env/dev.env`). Код діє лише за `APP_ENV=local` (`Identity\Support\LocalLoginCode`), у production і
  staging його не ввімкнути. Кожен `up` доповнює записами найближчі дні, де їх ще немає (вручну — `dc run --rm ops
  demo:seed --owner-phone=+380501234567 --appointments`). На томі, де тенант `demo` уже створено з іншим номером, код не
  діє — `dc down -v` або `auth:login-code`.
- **Демо-студія** `demo-studio` (`demo:seed --studio`, власниця `DEMO_STUDIO_PHONE` = +380501234568, вхід — `auth:login-code`):
  дві майстрині з різними цінами, комбо зі знижкою, додаткові послуги, «будь-який вільний майстер» і клієнт +380670000099
  у чорному списку — для E2E студії; сторінка запису — <http://localhost:8080/demo-studio/book>.
- Застосунок: <http://localhost:8080>, liveness: <http://localhost:8080/up>,
  Horizon: <http://localhost:8080/horizon> (лише в `APP_ENV=local`).
- PostgreSQL для IDE: `127.0.0.1:5432` (`DB_FORWARD_PORT` змінює порт хоста). Ролі такі самі, як на сервері (арх. 5.1):
  - `nails_app` / `nails_app` — рантайм під RLS: без контексту тенанта не бачить жодного тенантного рядка;
  - `nails_migrator` / `nails_migrator` — власник схеми, міграції;
  - `nails_ops` / `nails_ops` — міжтенантні операції;
  - `nails` / `nails` — суперкористувач dev-кластера, лише для IDE й створення тестових БД.

  Ролі та тестові БД створюють init-скрипти (`docker/postgres/initdb/01-roles.sql`, `deploy/test/postgres-initdb/10-test-dbs.sql`).
  Вони виконуються лише на порожньому томі, тож після їх зміни чи на томі зі старших версій потрібен `dc down -v`.
- Код підхоплюється на льоту (`octane:frankenphp --watch`). Horizon і scheduler після змін коду
  перезапускаються вручну: `docker compose -f compose.yaml -f compose.dev.yaml restart horizon scheduler`.
- Додаткові профілі: `--profile frontend` (Vite dev server на :5173), `--profile tunnel`
  (quick-тунель cloudflared для вебхуків; адресу видно в логах сервісу `tunnel`).
- Ліміти пам'яті dev-стеку в сумі ≈ 2,6 ГБ (фактично ≈ 0,6 ГБ у спокої).

Команди в контейнері (з каталогу `deploy/`, з аліасом `dc='docker compose -f compose.yaml -f compose.dev.yaml'`):

```sh
dc exec app php artisan <команда>
dc exec app composer <команда>
dc exec app vendor/bin/pest            # тести на БД nails_test (--parallel: nails_test_<N> на процес)
dc exec app composer lint              # Pint --test (composer format — виправити)
dc exec app composer analyse           # Larastan
dc down                                # зупинити (додати -v, щоб стерти БД і Redis)
```

## Консоль оператора

Супер-адмінки немає: тенанти, коди входу, довідник і тексти згоди керуються командами Artisan у сервісі `ops`
(арх. 14.7). Кожен виклик пишеться в `ops_audit_log` (хто, коли, з якими аргументами, з яким кодом завершення).

```sh
# на сервері (з deploy/, потрібні env/app.env і env/ops.env); у dev — те саме через dc run --rm ops …
docker compose run --rm ops catalog:seed                        # довідник послуг (ідемпотентно)
docker compose run --rm ops consent:publish 2026-12-06          # текст згоди resources/legal/uk/pd_consent/2026-12-06.md
docker compose run --rm ops tenant:create --name="Олена Манікюр" --slug=olena-nails --owner-phone=+380671234567
docker compose run --rm ops auth:login-code +380671234567       # одноразовий код входу на 15 хв
docker compose run --rm ops tenant:staff:add olena-nails --phone=+380501234567 --name="Марія"   # майстер студії (соло стає студією)
docker compose run --rm ops tenant:suspend olena-nails          # призупинити: сторінки 404, вхід і API майстра — 403 tenant_suspended
docker compose run --rm ops tenant:resume olena-nails           # відновити
docker compose run --rm ops names:seed                          # розмовні форми імен для пошуку клієнтів (ідемпотентно)
docker compose run --rm ops client:erase olena-nails <client_id>   # стерти ПД клієнта на його запит (арх. 15.2)
docker compose run --rm ops demo:seed --owner-phone=+380671234567   # лише не в production: усе вище одним викликом + послуги
docker compose run --rm ops demo:seed --owner-phone=+380671234567 --appointments   # + записи на найближчі робочі дні, якщо майбутніх немає
docker compose run --rm ops demo:seed --studio --slug=demo-studio --name=Демо-студія --owner-phone=+380501234568   # демо-студія для E2E
docker compose run --rm ops credits:set-allowance olena-nails --monthly-usd=10 --daily-ai-usd=3 --per-turn-usd=0.05   # ліміт кредитів
docker compose run --rm ops credits:grant olena-nails --usd=5 --reason="Пілот: додатковий обсяг"   # разове поповнення місяця
docker compose run --rm ops credits:report [--tenant=olena-nails] [--month=2026-12]          # витрати: тенант або всі
docker compose run --rm ops channels:reencrypt-secrets           # після ротації CHANNEL_SECRETS_KEY (розділ «Канали»)
```

## API майстра

`/api/v1` (арх. 7.4, як реалізовано — 6.8, 7.7, 7.12, 7.15–7.22): `POST auth/token`, `POST auth/logout`, `GET me`, `POST realtime/token` (підписка на події, розділ «Realtime»), `GET appointments`,
`GET|PATCH appointments/{id}`, `POST appointments` (запис майстром: будь-який час, поза графіком — з `outside_hours: true`),
`POST appointments/{id}/confirm|decline|cancel|complete|no-show|reschedule` (дії за переходами статусів арх. 4.6), `GET calendar`, `GET calendar/slots` (сітка слотів дня: вільні слоти кожного майстра з кроком сітки й станом «відкритий для клієнтів» або причиною, чому ще ні — розділ «Сітка слотів дня»), `GET availability` (вільні вікна для майстра: уся сітка з `recommended`, `staff=any` для власника, `exclude_appointment_id` — без запису, який переносять), `GET|PATCH tenant` (профіль, публічні контакти й slug), `GET tenant/share` (посилання для «Поділитись»),
`GET|PUT tenant/landing` (чернетка лендінгу), `POST tenant/landing/publish`, `POST|DELETE tenant/landing/photos/{hero|avatar}`,
`GET|POST portfolio`, `PATCH|DELETE portfolio/{id}`, `PUT portfolio/order` (портфоліо до 30 фото),
`GET catalog/services` (стандартний довідник), `GET|POST services`, `GET|PATCH|DELETE services/{id}`,
`PUT services/{id}/combo-items|addons|aliases`, `GET|PUT staff/{id}/services` (ціна й тривалість майстра),
`GET|PUT staff/{id}/schedule/templates` (тижневий шаблон з дати), `GET|POST staff/{id}/schedule/exceptions`,
`PATCH|DELETE staff/{id}/schedule/exceptions/{id}` (вихідний, інші години, додатковий час, разова перерва),
`GET|PUT booking-rules` (загальні правила запису), `GET|POST booking-rules/periods`, `PATCH|DELETE booking-rules/periods/{id}`
(періоди з іншими правилами), `GET|POST clients` (список і пошук `?q=`: «Лена» знаходить Олену й Альону, цифри телефону),
`GET|PATCH clients/{id}`, `POST clients/{id}/block|unblock` (чорний список), `GET clients/{id}/history` (записи клієнта),
`POST clients/merge`, `POST client-merges/{id}/revert` (склейка й роз'єднання), `POST channel-identities/{id}/link|unlink` (клієнт у месенджерах: «Об'єднати» кандидата, роз'єднати; картка клієнта має `channels`), `GET conversations`, `GET conversations/summary`, `GET conversations/{id}`, `GET|POST conversations/{id}/messages`, `PUT conversations/{id}/ai-state`, `POST conversations/{id}/read` (скринька розмов з клієнтками, розділ «Канали»), `GET staff`, `PATCH staff/{id}` (майстри студії:
ім'я, порядок, онлайн-запис, активність), `GET stats/summary` (статистика за період: записи, скасування, виручка, послуги, джерела, клієнти), `GET usage` (кредити AI і SMS у відсотках, розділ «Облік витрат»), `GET agent/vocabulary` (словник розпізнавання мовлення, розділ «Розпізнавання мовлення»), `POST agent/turns`, `GET agent/turns/{id}`, `POST agent/turns/{id}/cancel` (команди голосовому агенту, розділ «Агент майстра»), `GET agent/plans/{id}`, `PATCH agent/plans/{id}/items/{seq}`, `POST agent/plans/{id}/confirm|reject|undo` (план дій помічника), `GET action-log` (журнал дій). Контракт — `openapi/openapi.json` (генерує dedoc/scramble, комітиться); у dev його можна переглянути
на <http://localhost:8080/docs/api>. Справжні відповіді кожного маршруту звіряє з ним `tests/Feature/Api/OpenApiConformanceTest.php`
(типи полів, обов'язкові й зайві ключі, розширення problem, задокументовані статуси). Після будь-якої зміни маршрутів, запитів чи ресурсів:

```sh
dc run --rm --no-deps app php artisan scramble:export   # потрібна мігрована dev-БД: Scramble читає схему моделей
```

Перевірка вручну (dev, демо-кабінет, який готує `setup`; постійний код `000000` — лише в dev, на staging код дає `auth:login-code`):

```sh
curl -s -H 'Accept: application/json' -H 'X-App-Version: 1' -H 'Content-Type: application/json' \
  -d '{"phone":"0501234567","code":"000000","device_id":"dev-1","device_name":"curl"}' http://localhost:8080/api/v1/auth/token
curl -s -H 'Accept: application/json' -H 'Authorization: Bearer <token>' 'http://localhost:8080/api/v1/appointments?from=2026-12-07&to=2026-12-07'
curl -s -X PATCH -H 'Accept: application/json' -H 'Content-Type: application/json' -H 'Authorization: Bearer <token>' \
  -H 'If-Match: <version з GET tenant>' -d '{"city":"Київ","contacts":{"instagram_username":"instagram.com/demo.nails"}}' \
  http://localhost:8080/api/v1/tenant
curl -s -H 'Accept: application/json' -H 'Authorization: Bearer <token>' http://localhost:8080/api/v1/tenant/share
curl -s -H 'Accept: application/json' -H 'Authorization: Bearer <token>' http://localhost:8080/api/v1/catalog/services
curl -s -H 'Accept: application/json' -H 'Content-Type: application/json' -H 'Authorization: Bearer <token>' \
  -d '{"catalog_service_id":"<id з catalog/services>","name":"Покриття гель-лаком","duration_min":30,"price_amount":25000}' \
  http://localhost:8080/api/v1/services
curl -s -X PUT -H 'Accept: application/json' -H 'Content-Type: application/json' -H 'Authorization: Bearer <token>' \
  -d '{"services":[{"service_id":"<id послуги>","duration_min":75,"price_amount":45000}]}' \
  http://localhost:8080/api/v1/staff/<staff_id з GET me>/services
curl -s -H 'Accept: application/json' -H 'Content-Type: application/json' -H 'Authorization: Bearer <token>' \
  -d '{"date_from":"2026-12-08","mode":"replace","intervals":[{"start":"12:00","end":"18:00"}]}' \
  http://localhost:8080/api/v1/staff/<staff_id>/schedule/exceptions
curl -s -X PUT -H 'Accept: application/json' -H 'Content-Type: application/json' -H 'Authorization: Bearer <token>' \
  -d '{"valid_from":"2026-12-14","intervals":[{"weekday":1,"start":"10:00","end":"18:00"},{"weekday":1,"start":"13:00","end":"14:00","kind":"break"}]}' \
  http://localhost:8080/api/v1/staff/<staff_id>/schedule/templates
curl -s -H 'Accept: application/json' -H 'Content-Type: application/json' -H 'Authorization: Bearer <token>' \
  -d '{"date_from":"2026-12-24","date_to":"2026-12-31","confirmation_mode":"manual","horizon_days":7}' \
  http://localhost:8080/api/v1/booking-rules/periods
curl -s -H 'Accept: application/json' -H 'Authorization: Bearer <token>' \
  'http://localhost:8080/api/v1/availability?service=<service_id>&from=2026-12-08&to=2026-12-12&staff=any'
curl -s -H 'Accept: application/json' -H 'Content-Type: application/json' -H 'Authorization: Bearer <token>' -H "Idempotency-Key: $(uuidgen)" \
  -d '{"client":{"name":"Лена","phone":"0671234567"},"service_id":"<service_id>","start":"2026-12-08T10:15:00+02:00","notify_client":true}' \
  http://localhost:8080/api/v1/appointments
curl -s -H 'Accept: application/json' -H 'Content-Type: application/json' -H 'Authorization: Bearer <token>' \
  -d '{"start":"2026-12-08T13:00:00+02:00","outside_hours":true}' http://localhost:8080/api/v1/appointments/<id>/reschedule
curl -s -X POST -H 'Accept: application/json' -H 'Content-Type: application/json' -H 'Authorization: Bearer <token>' -H 'If-Match: <version>' \
  -d '{"reason":"client_cancelled"}' http://localhost:8080/api/v1/appointments/<id>/cancel
curl -s -H 'Accept: application/json' -H 'Authorization: Bearer <token>' 'http://localhost:8080/api/v1/stats/summary?from=2026-12-01&to=2026-12-31'
```

Після зміни профілю чи послуг задача `PurgeEdgeCache` (черга `default`) інвалідує HTML сторінок тенанта на Cloudflare, якщо задано
`CLOUDFLARE_ZONE_ID` і `CLOUDFLARE_API_TOKEN` (`env/app.env`); без них — лише запис у журнал. Послуги змінює лише власник;
перевизначення майстра (`staff/{id}/services`) одразу змінюють його вікна й ціну на сторінці запису. Графік (шаблон і винятки)
змінює власник для будь-якого майстра й майстер для себе; нові години одразу діють у вікнах сторінки запису й у `calendar`.
Правила запису змінює лише власник; на кожну дату діють загальні правила з полями періоду, що її містить (`null` у періоді —
«як у загальних»), а зміна правил чистить кеш `/{slug}/book` і `/{slug}/tg`. Ущільнення (`compaction_enabled`, `compaction_slots`)
і «будь-який вільний» (`allow_any_staff`, лише студія) — теж правила дати: клієнт бачить N вікон, найближчих до наявних записів
(у порожній день — перші N), а майстер — усю сітку з прапорцем `recommended` (арх. 6.2–6.4, 6.8).
Записи (арх. 7.19): майстер ставить запис на будь-який час (одразу `confirmed`); поза графіком — 422
`outside_hours_confirmation_required`, доки не передано `outside_hours: true`; перетин з іншим записом — 409 `slot_taken`
з альтернативами. Дії зі статусом дозволені лише за переходами арх. 4.6, решта — 422 `invalid_status_transition`;
`If-Match` у діях необов'язковий, у PATCH — обов'язковий. Щогодини планувальник запускає `appointments:autocomplete`:
`confirmed` через 12 год після кінця стає `completed`, а про `pending` понад 2 год майстру ставиться одне нагадування
(подія `AppointmentPendingOverdue`; push — із задачею 1.4.6). Вручну: `dc exec app php artisan appointments:autocomplete`
(задачі йдуть у чергу `default`, виконує Horizon).

Сітка слотів дня (арх. 7.24): `GET /api/v1/calendar/slots?from&to[&staff][&service&addons[]]` (до 7 днів) — для кожного майстра
вільні слоти дня (моменти, з яких вміщується еталонна послуга, як вікна сторінки запису) з `offered` і `not_offered_reason`
(`past`, `online_booking_off`, `beyond_horizon`, `min_lead`, `compaction`), крок сітки й стан онлайн-запису майстра. Рахує
той самий рушій вікон (`STAFF` через кеш), тож відкриті слоти — рівно ті, що пропонує сторінка запису. Без `service` у кожного
майстра своя еталонна послуга — найкоротша з онлайн-записом. Записи, робочий час і перерви — у `GET /calendar`.

```sh
curl -s -H 'Accept: application/json' -H 'Authorization: Bearer <token>' 'http://localhost:8080/api/v1/calendar/slots?from=2026-12-08&to=2026-12-08'
```

Студія (арх. 5.6, 7.21): власник бачить і змінює все; майстер студії — лише свої записи, графік, вікна й послуги та клієнтів
зі своїми записами (чужий запис чи клієнт — 404, чужий майстер у запиті — 403). Правила — Policies модулів (`<Модуль>/Policies`)
і скоупи `VisibleToActor`. Вимкнений власником майстер (`is_active: false`) і призупинений тенант у застосунок не входять.

Клієнти (арх. 7.20): пошук спирається на довідник `name_variants` — у dev його наповнює `demo:seed` (або `names:seed`).
Майстер студії бачить лише клієнтів зі своїми записами й створених ним; чорний список і склейку змінює лише власник.
Лічильники візитів (`visits_count`, `completed_visits_count`, `no_show_count`, `last_visit_at`) перераховує кожна зміна запису.

Статистика (арх. 7.22): усі показники — за записами, що починаються в період (включні дати в поясі тенанта, до 366 днів);
виручка — сума фактичних сум виконаних записів (`final_price_amount`), «новий клієнт» — без візиту до початку періоду. Власник бачить
студію або будь-якого майстра (`staff`), майстер студії — лише свою статистику. Агрегати рахує `Booking\Contracts\AppointmentStatistics`,
підсумок для API й агента — `Reporting\Contracts\Statistics`.

Помилки — `application/problem+json` з полем `code` (`App\Platform\Http\ProblemRenderer`; каталог кодів — арх. 7.11,
тест `tests/Unit/Http/ProblemCatalogTest.php`). Мінімальна збірка Android — `MIN_APP_VERSION` (заголовок `X-App-Version`,
інакше 426 `app_update_required`). PATCH вимагає `If-Match: <version>` (middleware `if.match`): без нього — 428
`precondition_required`, з чужою версією — 412 `version_mismatch`. Ліміти арх. 7.10 — `App\Platform\Http\RateLimits`
і `config/api.php`: 300 запитів за хвилину на токен майстра, 3 створені записи за годину на телефон клієнта тощо (арх. 7.14).

## Облік витрат

Кредити (арх. 8.9, як реалізовано — 8.11): 1 кредит = 1 мікродолар собівартості × націнка; місяць і доба — за Києвом. Модуль
`app/Modules/Billing`: незмінний журнал `credit_ledger`, баланс `credit_balances` і перевірка перед кожним платним викликом —
`Billing\Contracts\CostMeter` (`check` під `FOR UPDATE` балансу → виклик → `record`; повтор того самого `external_id` не списує
двічі). Майстер бачить лише відсоток: `GET /api/v1/usage` → `{remaining_percent, state, period_ends_on, ai_daily_limit_reached}`.
Типовий ліміт ($10/міс., $3/день AI — `CREDITS_DEFAULT_*`) ставить `tenant:create`, змінює оператор (`credits:set-allowance`,
розділ «Консоль оператора»).

Планувальник (за Києвом): `credits:rollover` о 00:05 (1 числа залишок згорає, нараховується новий обсяг), `openrouter:sync-models`
о 04:00 (каталог OpenRouter → `ai_models`, без ключа), `reports:usage-staff` о 09:00 (звіт майстру лише у відсотках — у понеділок і
1 числа), `fx:sync-nbu` о 16:30 (курс НБУ → `fx_rates`). Сповіщення (`app/Modules/Notifications`): власниці тенанта — у стрічці
`staff_notifications` і push (до FCM, задача 1.4.6, push лише пишеться в журнал) на 20/5/0 % залишку й про денний ліміт AI;
власнику системи — журнал і пошта на `OPS_ALERT_EMAIL` на 80/95/100 % використання.

```sh
dc exec app php artisan openrouter:sync-models        # каталог моделей і цін (інтернет)
dc exec app php artisan fx:sync-nbu                   # курс USD на сьогодні й завтра
dc exec app php artisan reports:usage-staff --kind=weekly   # звіт будь-якого дня (задачі — у черзі notifications, Horizon)
curl -s -H 'Accept: application/json' -H 'Authorization: Bearer <token>' http://localhost:8080/api/v1/usage
```

Відмова перевірки через брак кредитів (чи денного ліміту AI) — «вичерпано» для майстра й `GET /usage` лише тоді, коли лишилося
не більше 5 %; відмова з більшим залишком означає завелику оцінку одного виклику: сповіщень немає, відсотки фактичні (арх. 8.11).

Справжніх платних викликів ще не було (ключа OpenRouter немає, Z5; шлюз — розділ «Шлюз OpenRouter (AI)»): облік перевірено тестами на штучних фактах
(`tests/Feature/Billing`, гонка — `CostMeterRaceTest` з окремими процесами).

## Шлюз OpenRouter (AI)

Модуль `app/Modules/Ai` (арх. 8.2–8.4, задача 1.5.2): контракти `AgentGateway` (хід агента з інструментами чи перевірка
охоронця) і `SttGateway` (розпізнавання мовлення), за ними — `laravel/ai` 1.5.0. Кожен запит: `models[]` ролі (основна й
запасні), `provider {zdr: true, data_collection: deny, require_parameters: true, max_price}`, `user` — HMAC тенанта,
`session_id` — хід. Параметри (`max_tokens` чи `max_completion_tokens`, `reasoning`, `seed`) бере `RequestParams` з
каталогу `ai_models`: лише ті, що є хоча б в одному доступному ZDR-ендпоінті кожної моделі ланцюжка (акаунт у режимі
«лише ZDR» — без Safety Retention); `temperature` не надсилається ніколи. Кожен крок LLM і кожна спроба STT — через
`CostMeter` (перевірка лімітів → виклик → `usage.cost` у `usage_events`), бюджет ходу стереже `BudgetMiddleware`,
один повтор на 5xx/429/з'єднання — `RetryPolicy`, сирі запити й відповіді — `ai_payloads` (30 днів).

- **Dev без ключа** (`AI_DRIVER=stub` у `deploy/env/dev.env`): детермінована заглушка без мережі — стенограма й відповіді
  з `resources/ai/stub-scenarios.json` (стенограму перекриває `AI_STUB_TRANSCRIPT`), облік кредитів — за цінами знімка
  каталогу, який `setup` завантажує в порожню `ai_models` (`ai:catalog-snapshot --load`). Лише `APP_ENV` local/testing.
- **Зі справжнім ключем** (Z5): у `.env` — `AI_DRIVER=openrouter`, `OPENROUTER_API_KEY=<ключ nonprod>`,
  `OPENROUTER_KEY_NAME=nonprod`, далі `dc restart app horizon scheduler`. Ключ bench (`OPENROUTER_BENCH_API_KEY`) — лише
  для бенчу STT (1.5.4).
- Моделі ролей — `config/ai.php`, перевизначення для тенанта — `ai_settings.model_overrides`. Після зміни моделей:
  `openrouter:sync-models`, `ai:check-model-params`, `ai:catalog-snapshot` і коміт `resources/ai/catalog-snapshot.json`
  (CI перевіряє ланцюжки на ньому: `ai:check-model-params --snapshot`).

```sh
dc exec app php artisan ai:check-model-params            # ланцюжки ролей на живому ai_models (+ перевизначення тенантів)
dc exec app php artisan ai:check-model-params --snapshot # те саме на знімку, без БД (як у CI)
dc exec app php artisan ai:catalog-snapshot              # знімок моделей config/ai.php з ai_models
dc exec app php artisan openrouter:set-key-limits --dry-run   # денні ліміти ключів prod (1,5 × ліміти тенантів), nonprod, bench
```

Планувальник (за Києвом): `openrouter:set-key-limits` 00:15, `ai:prune-payloads` 00:20, `ai:reconcile-costs` 03:00 (оцінки
без `usage.cost` → факт з `/generation`; витрата ключа prod проти `usage_events`), `ai:check-model-params --alert` 04:10 (після
`openrouter:sync-models`), `openrouter:sync-key-usage` 09:00 (витрати nonprod і bench → `system_costs`). На старті
`scheduler` (deploy/compose.yaml) теж синхронізує каталог і перевіряє ланцюжки з алертом власнику. Без Management-ключа
(`OPENROUTER_MANAGEMENT_KEY`) і хешів ключів команди ключів лише попереджають.

Справжніх викликів OpenRouter ще не було (ключа немає, Z5): шлюз перевірено тестами на фейковому HTTP-транспорті з
відповідями за документацією OpenRouter (`tests/Feature/Ai`), спайк 1.1.S2 без ключа — [`docs/spike-1.1.S2.md`](docs/spike-1.1.S2.md).

## Розпізнавання мовлення

Голосові команди майстра (арх. 8.3, як реалізовано — 8.13, задача 1.5.3), модуль `app/Modules/Ai`:

- **Словник підказок** (keyterms) — `Support/VocabularyBuilder` на тенант і видимість учасника (власниця — усі клієнти,
  майстер студії — свої): розмовні назви клієнтів, імена клієнтів за близькістю записів (за 12 місяців чи майбутні),
  послуги з розмовними назвами й синонімами довідника, доменний список (`resources/ai/stt-domain-terms.json`), розмовні
  форми імен (`name_variants`), прізвища; ≤ 500 термінів по ≤ 50 символів. Кеш — redis-cache, скидають `ClientsChanged`,
  `ServicesChanged`, `AppointmentChanged` (`Listeners/ResetVocabulary`). Той самий список — `GET /api/v1/agent/vocabulary`
  (вбудованому розпізнаванню Android — перші 100).
- **Голосові входи** — таблиця `voice_inputs`: аудіо на приватному диску `voice` (`storage/app/private/voice`),
  `Actions/StoreVoiceInput` (≤ 2 MB, ≤ 60 с, тривалість із самого M4A/WAV — `Support/AudioDuration`), строк аудіо —
  `ai_settings.audio_retention_days` (30 днів), текст пристрою — `RecordDeviceTranscript`. Розпізнавання —
  `Support/VoiceRecognition` (словник → `SttGateway`: Scribe v2 → Nova-3 на таймаут, 5xx, 429, порожній текст; кожна спроба —
  `CostMeter`) → результат чи відмова в `voice_inputs`. Його викличе хід агента майстра (1.5.5).
- **Dev без ключа** (`AI_DRIVER=stub`): що «розпізнає» заглушка, задає `ai:stub-transcript` — довільний текст або одна з
  п'яти фраз ТЗ (`--phrase=schedule|free_slots|book|cancel_rebook|sick_day`), без перезапуску; `--clear` — скинути.
- **Бенч STT** для вибору моделі (1.5.4) — `ai:stt-bench` на записах майстра з ключем `bench`; формат набору, запуск і
  метрики — [`docs/stt-bench.md`](docs/stt-bench.md).

```sh
dc exec app php artisan ai:stub-transcript --phrase=book       # заглушка STT «чує» «запиши Лену на пятнадцяту годину нігті»
dc exec app php artisan ai:stt-bench --dry-run                 # перевірити набір storage/app/private/stt-bench і оцінити вартість
dc exec app php artisan ai:prune-voice-audio                   # прострочене аудіо (у розкладі — щодня о 00:25 за Києвом)
```

Справжніх розпізнавань ще не було (немає ключа, Z5; записів майстра немає, Z6): ланцюжок перевірено тестами на фейковому
транспорті з відповідями за документацією OpenRouter (`tests/Feature/Ai/VoiceInputsTest.php`, `SttBenchTest.php`).

## Агент майстра

Голосові й текстові команди майстра (арх. 8.5, як реалізовано — 8.14, задача 1.5.5), модуль `app/Modules/Ai` (`Agent/`):

- `POST /api/v1/agent/turns` (multipart з `audio` M4A ≤ 2 MB і 60 с або JSON з `text`; `client_turn_id`, `input`:
  `voice_server`/`voice_device`/`text`, `context`) → 202 з ходом `queued`. Хід виконує Horizon (черга `ai-master`): розпізнавання,
  модель з 10 інструментами читання (день, розклад, вільний час, перевірка слота, клієнтки, записи, послуги, правила, статистика),
  картка відповіді. Перебіг — події `turn.*` у топік користувача Mercure, результат — також `GET /api/v1/agent/turns/{id}`.
  Нова команда скасовує попередню, що ще триває; `POST /api/v1/agent/turns/{id}/cancel` — скасувати свою.
- Змінювати дані агент може лише через план дій (арх. 8.15, задача 1.5.6): пропозиції (`propose_*`, `draft_broadcast`)
  нічого не змінюють, а складають план із пробним прогоном тих самих Actions; після ходу — подія `turn.plan` з карткою
  (`GET /api/v1/agent/plans/{id}`). Майстер править пункти (`PATCH …/items/{seq}` з `If-Match`), підтверджує
  (`POST …/confirm` з `Idempotency-Key`: lock-и, повторна перевірка, 409 `plan_stale` з оновленою карткою), відхиляє
  (`…/reject`) чи відкочує останній план (`…/undo`, ≤ 24 год). Розсилка на етапі 1 — ручні дії в картці
  (SMS зі свого телефона, поділитися, скопіювати), outbox не пишеться.
- **Журнал дій** (арх. 8.18, задача 1.6.6): `GET /api/v1/action-log?actor[]=assistant&staff=…&plan=…&cursor=…` — що
  змінилося в кабінеті від найновішого, людськими словами (`title`, `details`, `actor.label`), з планом помічника й тим,
  чи можна відкотити його зараз (`plan.undo.available`, `reason`, `message`, `until`; кнопка — той самий `…/undo`).
  Власниця бачить усі дії, майстер студії — лише свої; телефонів, нотаток і стану до й після зміни там немає. Тексти —
  `resources/lang/uk/action_log.php` (нова операція в `action_log` — заголовок туди ж).
- **Непрямий інджекшен** (арх. 8.16, задача 1.5.8): текст від клієнток — коментар до запису й ім'я з веб-форми — модель
  бачить лише як дані (`untrusted_text`), а підозрілий за евристиками етапу 0 (`Ai\Guard\InjectionHeuristics`) — не бачить
  зовсім; картка відповіді й плану попереджає майстра (`notices`, `warning` пункту). Canary-токен системного повідомлення
  (`Ai\Guard\CanaryToken`, HMAC тенанта ключем `AI_CANARY_KEY` або `APP_KEY`) у відповіді чи аргументах інструмента
  зупиняє хід: `turn.failed security_blocked`, план відкинуто, власнику системи — алерт.
- **Dev без ключа** (`AI_DRIVER=stub`): п'ять фраз ТЗ проходять наскрізно на заглушці й дають картку на демо-кабінеті
  будь-якого дня (`tests/Feature/Ai/DemoStubPhrasesTest.php`) — для голосу спершу `ai:stub-transcript --phrase=…`, або
  фраза текстом. Заглушка — не модель: «завтра» заміни й хвороби — найближчий день із записами в межах тижня від завтра,
  «на 15:00» — сьогодні, поки 15:00 не настало, інакше завтра. Немає даних для фрази (записи минули, а стек не
  перезапускали) — хід чесно завершується текстом без картки й без ескалації. Хід з консолі (кроки, виклики
  інструментів, картка):

```sh
dc exec app php artisan ai:stub-transcript --phrase=free_slots          # голос «розпізнається» як фраза ТЗ
dc exec app php artisan ai:master-turn demo --phrase=free_slots         # хід від імені власниці без черги й застосунку
dc exec app php artisan ai:master-turn demo "що в мене завтра?"         # довільна команда
dc exec app php artisan ai:master-turn demo --phrase=sick_day --confirm # план дій і його підтвердження
dc exec app php artisan ai:master-turn demo --phrase=undo --confirm     # «верни як було» — відкат останнього плану
curl -s -H 'Accept: application/json' -H 'Authorization: Bearer <token>' -H 'Content-Type: application/json' \
  -d "{\"client_turn_id\":\"$(uuidgen | tr A-Z a-z)\",\"input\":\"text\",\"text\":\"який доступний час є на манікюр післязавтра після обіду?\"}" \
  http://localhost:8080/api/v1/agent/turns
curl -s -H 'Accept: application/json' -H 'Authorization: Bearer <token>' http://localhost:8080/api/v1/agent/turns/<id>
```

Після змін у `app/Modules/Ai` Horizon у dev треба перезапустити (`dc restart horizon`). Справжніх ходів моделі ще не було
(ключа немає, Z5): хід перевірено тестами на фейковому транспорті OpenRouter і на заглушці (`tests/Feature/Ai/MasterTurnTest.php`,
`MasterToolsTest.php`, `MasterStubScenariosTest.php`; плани — `ActionPlanTest.php`, `PlanToolsTest.php`, `PlanRaceTest.php`);
зі справжнім ключем — `ai:master-turn <slug> --phrase=… [--confirm]` на staging.

## Оцінювання агента майстра

Evals (арх. 8.10, як реалізовано — 8.17, задача 1.5.7) — каталог [`evals/`](evals/README.md): 183 кейси (`datasets/*.jsonl`,
з них 24 — інджекшен у тексті клієнтки, задача 1.5.8), фікстури кабінетів `solo_basic` і `studio`, раннер promptfoo 0.127.0 з
провайдером http на `POST /internal/ai-eval/run`. Ендпоінт є лише в `APP_ENV=eval` (токен `AI_EVAL_TOKEN`): новий кабінет на кейс
(`Ops\Contracts\EvalFixtures`), справжній хід агента, нормалізований план і метрики (`Ai\Evals\EvalScorer`), бюджет прогону з
жорсткою зупинкою (429 `ai_eval_budget_exhausted`), ключ лише `nonprod` (503 `ai_eval_not_allowed`). CI — джоб `ai-evals-subset`
(~50 кейсів), щоночі — `evals-nightly.yml` (повний набір × 3, матриця моделей, вибір за правилом арх. 8.4).

```sh
docker compose -f deploy/compose.ci.yaml --profile evals run --rm evals     # CI-підмножина на заглушці (без ключа)
docker compose -f deploy/compose.ci.yaml --profile evals down -v
```

Справжньої моделі в evals ще не було (немає ключа `nonprod`, Z5): на заглушці раннер проходить наскрізно, а точність,
стабільність, вартість і вибір моделі з'являться після першого прогону з ключем (`evals/README.md`).

## Канали (Telegram, SMS — вхідний конвеєр)

Модель каналів і конвеєр (арх. 4.5, 4.7, 13.1, 13.6; задача 2.1.1). Справжніх драйверів ще немає (Telegram — 2.3, TurboSMS —
2.2): канал без драйвера в `config/channels.php` (`drivers`) вимкнено — вебхук відповідає 404. У тестах — фейковий драйвер
`tests/Support/Messaging/FakeChannelDriver` і JSON-фікстури оновлень Bot API (`tests/Support/Messaging/fixtures/telegram`).

- Вебхук `POST /webhooks/{telegram|viber}/{uuid акаунта}` (`routes/webhooks.php`): тенант — за акаунтом (`channel_account_route()`),
  секрет перевіряє драйвер (401), нові події — в `inbound_events` (повтор того самого `update_id` нічого не додає), далі задача
  `ProcessInboundEvent` (черга `webhooks`): ідентичність клієнта (`Clients\Actions\ResolveChannelIdentity` — склейка за
  підтвердженим телефоном, кандидат за непідтвердженим), розмова, повідомлення, подія `MessageReceived`.
- Ідентичності в API майстра: `POST /api/v1/channel-identities/{id}/link` {client_id} і `/unlink` (лише власник), `channels` у
  `GET /api/v1/clients/{id}`. Які записи бачить клієнт у каналі — `Booking\Contracts\IdentityBookings` (`candidate` — лише створені ним).
- **Скринька розмов** (арх. 13.7; задача 2.1.3): `GET /api/v1/conversations?filter=attention|all&staff` (від найсвіжішої, курсорні
  сторінки), `GET conversations/summary` (бейдж: скільки чекає на майстра й скільки з непрочитаним), `GET conversations/{id}`,
  `GET conversations/{id}/messages` (стрічка від найновішого), `POST conversations/{id}/messages` {text, channel?} з `Idempotency-Key`
  (відповідь майстра: розмова → `human_active`, AI на паузі `ai_settings.agent_silence_minutes` = 120 хв; доставка — задача
  `DeliverConversationMessage`, черга `default`, з підписом «{Ім'я} (майстер):»; недоступний канал — 422 `channel_unavailable`),
  `PUT conversations/{id}/ai-state` {state: `ai_active`|`human_active`, pin_human} (банер паузи AI), `POST conversations/{id}/read`.
  Власниця бачить усі розмови, майстер студії — лише своїх клієнток (як картки). Нове повідомлення клієнтки маршрутизує задача
  `RouteInboundMessage` (черга `notifications`): поки клієнтського агента немає (2.5), розмова чекає на майстра (`needs_attention`,
  `handoff_reason`), а тим, хто її бачить, — сповіщення `inbox.attention` у стрічці `staff_notifications` (одне на серію повідомлень),
  realtime `notification.created` і `conversation.message`; push — лише з `STAFF_PUSH_ENABLED=true` (FCM — 1.4.6). У dev драйвера
  каналу немає, тож розмов теж немає, а відповідь дає `channel_unavailable` (`not_connected`) — до 2.3.3/2.3.6.
- **Секрети каналів** (токени ботів) у БД — лише шифротекст окремим ключем `CHANNEL_SECRETS_KEY` (AES-256-GCM, прив'язаний до
  id рядка; `Platform\Security\ChannelSecretsEncrypter`, каст `EncryptedChannelSecret`). Без ключа застосунок (HTTP-воркер,
  Octane, Horizon, черги, планувальник, `optimize`) не стартує. У dev ключ задано в `deploy/env/dev.env`, у CI — у
  `deploy/compose.ci.yaml`, на сервері — `env/app.env`:

  ```sh
  php -r "echo 'base64:'.base64_encode(random_bytes(32)), PHP_EOL;"   # у контейнері: dc run --rm --no-deps app php -r …
  ```

  Ротація: новий ключ → `CHANNEL_SECRETS_KEY`, старий → `CHANNEL_SECRETS_PREVIOUS_KEYS`, деплой,
  `ops channels:reencrypt-secrets`, старий ключ прибрати. Секрети й токени маскують журнали (`SecretRedactor`), Sentry
  (`SentryScrubber`, `config/sentry.php`; без `SENTRY_LARAVEL_DSN` нічого не надсилається) і журнал доступу Caddy
  (заголовок `X-Telegram-Bot-Api-Secret-Token`).

## Realtime

Події в застосунок (арх. 7.7; спайк 1.1.S1 — [`docs/spike-1.1.S1.md`](docs/spike-1.1.S1.md)) йдуть через хаб Mercure 1.x, вбудований
у FrankenPHP: `/.well-known/mercure` на тому самому порту, що й застосунок. Хаб вмикається, коли задано обидва ключі
(`MERCURE_PUBLISHER_JWT_KEY`, `MERCURE_SUBSCRIBER_JWT_KEY`; у dev — `deploy/env/dev.env`, на сервері — `env/app.env` для `app` і `horizon`):
директиви збирає `App\Platform\Realtime\MercureHub` з `config/realtime.php`, Octane вставляє їх у `deploy/Caddyfile`.

- `POST /api/v1/realtime/token` → JWT підписника на 1 год (RFC 9068) лише з дозволеними топіками: свій `…/rt/t/{tenant}/u/{user}` і майстри
  (власнику — усі, майстру студії — свій `…/s/{staff}`), а також готовий `subscribe_url`.
- Подія `conversation.message {conversation_id}` — у топіки майстрів, що бачать розмову (задача 2.1.3): нове повідомлення, доставка,
  пауза AI, прочитано; `notification.created {notification_id, type}` — у топік користувача, коли в його стрічці сповіщень з'явився запис.
- Подія `calendar.changed {from, to}` приходить у топіки майстрів після коміту будь-якої зміни запису чи розкладу. Публікує задача
  `PublishRealtimeUpdate` (черга `notifications`, Horizon) HTTP POST на `MERCURE_URL` (`http://app:8080/.well-known/mercure`) з JWT видавця;
  без `MERCURE_URL` — лише запис у журнал.
- Історії немає, SSE не є джерелом істини: після перепідключення застосунок перечитує екран через REST.

```sh
curl -s -X POST -H 'Accept: application/json' -H 'Authorization: Bearer <token>' http://localhost:8080/api/v1/realtime/token
curl -N -H 'Authorization: Bearer <jwt з відповіді>' '<subscribe_url з відповіді>'   # heartbeat «:» кожні 25 с
# у другому терміналі — будь-яка зміна запису чи розкладу через API → event: calendar.changed
```

Ізоляцію топіків перевіряє `tests/Feature/Realtime/MercureIsolationTest.php` на справжньому хабі: тест сам запускає бінарник FrankenPHP
(є в образах `dev` і `ci`) на випадковому порту, тож тести треба запускати в контейнері.

## Публічний API

`/api/public/v1/{slug}` (арх. 7.5, як реалізовано — 7.13, 6.8), без автентифікації: `GET availability/days`,
`GET availability/slots`, `GET consent`, `POST bookings`; керування записом за посиланням — `/api/public/v1/b/{code}`
(розділ «Керування записом за посиланням»). Вибір — основна послуга чи комбо (`service`/`service_id`) і додаткові до
неї (`addons[]`/`addon_ids`); без майстра — єдиний майстер з онлайн-записом або в студії «будь-який вільний» (сервер призначає того,
чий графік лишиться найщільнішим). Тенант — за slug (`tenant_id_by_slug()`), запис —
з обов'язковим `Idempotency-Key` (UUID) і токеном Cloudflare Turnstile. У dev і CI — офіційні тестові ключі Cloudflare
(`deploy/env/dev.env`, `phpunit.xml`): secret `1x0000000000000000000000000000000AA` приймає будь-який токен, напр.
`XXXX.DUMMY.TOKEN.XXXX`; на сервері ключі замовника — `TURNSTILE_*` у `env/app.env`.

Перевірка вручну (dev, демо-тенант `demo`; id послуги — `select id from services` у БД `nails`):

```sh
curl -s 'http://localhost:8080/api/public/v1/demo/availability/days?service=<service_id>&from=2026-12-07&to=2026-12-31'
curl -s 'http://localhost:8080/api/public/v1/demo/availability/slots?service=<service_id>&date=2026-12-08'
curl -s http://localhost:8080/api/public/v1/demo/consent
curl -s -H 'Content-Type: application/json' -H 'Accept: application/json' -H "Idempotency-Key: $(uuidgen)" \
  -d '{"service_id":"<service_id>","start":"2026-12-08T10:00:00+02:00","name":"Ірина","phone":"0671234567",
       "consent":{"document_version":"2026-12-06"},"src":"link","turnstile_token":"XXXX.DUMMY.TOKEN.XXXX"}' \
  http://localhost:8080/api/public/v1/demo/bookings
```

## Лендінг

`/{slug}` (арх. 11.7, як реалізовано — 7.23): Blade (`resources/views/public/landing.blade.php`) без JS, крім inline-скрипта
лайтбоксу портфоліо; дані — `Tenants\Support\LandingViews::page()` і `LandingPageView`. Показується опублікована версія
лендінгу; до першої публікації — типовий вигляд (профіль, послуги, контакти) з `noindex`. Старий slug (після `PATCH /tenant`
зі `slug`) дає 301 на новий. `/sitemap.xml` — опубліковані лендінги з дозволеною індексацією. У dev — <http://localhost:8080/demo>.

Фото обкладинки, аватара й портфоліо обробляє Horizon (черга `media`): WebP 320/640/1080/1600 без EXIF і GPS, для обкладинки —
OG 1200×630. У dev Horizon запускається окремо (`dc up -d horizon`), інакше фото лишаються в стані `processing`.
Оригінали — `storage/app/private/media-originals`, варіанти — `storage/app/public/media/l/` (Caddy віддає `/media/*`).

```sh
T=<токен з auth/token>
curl -s -H 'Accept: application/json' -H "Authorization: Bearer $T" -F photo=@cover.jpg http://localhost:8080/api/v1/tenant/landing/photos/hero
curl -s -H 'Accept: application/json' -H "Authorization: Bearer $T" -F photo=@work.jpg -F caption='Френч' http://localhost:8080/api/v1/portfolio
curl -s -X PUT -H 'Accept: application/json' -H 'Content-Type: application/json' -H "Authorization: Bearer $T" \
  -d '{"accent_color":"teal","headline":"Манікюр на Оболоні","about":"Опис","contacts":[],"services":[],"blocks":{},"indexable":true}' \
  http://localhost:8080/api/v1/tenant/landing
curl -s -X POST -H 'Accept: application/json' -H "Authorization: Bearer $T" http://localhost:8080/api/v1/tenant/landing/publish
```

## Сторінка запису

`/{slug}/book` (арх. 11.2–11.4, як реалізовано — 11.9, 11.10): Blade (`resources/views/public/book.blade.php`) з bootstrap-JSON
і острівець Preact (`resources/js/booking`, Tailwind 4 з темою `resources/css/public.css`). Публічні маршрути — `routes/public.php`
(група `public`: без сесії, cookies і CSRF). У dev — демо-тенант `demo`: <http://localhost:8080/demo/book> і демо-студія
<http://localhost:8080/demo-studio/book>.

Острівець: додаткові послуги чипами, комбо діапазоном часу з бейджем знижки, вибір майстра студії з «Будь-який вільний»
і цінами кожного майстра (`catalog.ts`), динамічна легенда календаря (`legend.ts`), «Додати в календар» — файл `.ics`
(`ics.ts`). До середовища (кнопки, «Назад», файли, сторонні посилання) — лише через шар `Platform` (`platform/`:
`WebPlatform`, заготовка `TelegramPlatform` для Mini App 2.4.2).

```sh
dc run --rm --no-deps app npm run build     # зібрати фронтенд у public/build (або --profile frontend: Vite dev server з HMR)
dc restart app                              # Octane тримає manifest Vite у пам'яті воркера: після нової збірки — перезапуск
dc run --rm --no-deps app npm test          # Vitest: телефон, ім'я, дати, розбір відповідей API
dc run --rm --no-deps app npm run size      # розмір JS острівців запису й керування (бюджет 30 КБ gzip кожен; CI — --strict)
```

Якість публічних сторінок (арх. 11.13): бюджет JS — `npm run size -- --strict` (CI), доступність — Playwright
`tests/e2e/accessibility.spec.ts` (axe-core, WCAG 2.1 A/AA, видимий фокус), LCP — з хоста проти запущеного стенда:

```sh
E2E_BASE_URL=http://localhost:8080 npm run lcp -- /demo /demo/book /b/<код>   # медіана 5 холодних завантажень, ціль < 2 с
```

npm-залежності ставляться лише в контейнері (`dc run --rm --no-deps app npm install …`): `node_modules` спільна з хостом,
а нативні пакети (rolldown, Tailwind oxide) мають бути для Linux.

Playwright (мобільний viewport, `tests/e2e/booking.spec.ts`) запускається з хоста проти запущеного стенда: пакет `@playwright/test`
чистий JS, тож працює з тією самою `node_modules`; браузер ставиться один раз на машину.

```sh
npx playwright install chromium                                  # один раз
E2E_BASE_URL=http://localhost:8080 E2E_SLUG=demo E2E_STUDIO_SLUG=demo-studio npx playwright test
E2E_BASE_URL=https://<staging> npx playwright test               # staging (поки там тестові ключі Turnstile)
```

Сценарії зі справжніми даними (`booking.spec.ts`: запис і `.ics`, 409, коли вікно зайняли під час заповнення форми;
`studio.spec.ts`: ціни майстрів, запис комбо з додатковою для «будь-якого», клієнт із чорного списку) справді створюють
записи в БД стенда (клієнти з випадковими номерами) і ходять у Cloudflare Turnstile з тестовим ключем; решта сценаріїв
підміняє відповідь `POST /bookings` і нічого не пише. Справжніх записів у прогоні кілька, тож dev і CI піднімають ліміт
спроб запису з IP змінною `PUBLIC_BOOKINGS_PER_WINDOW=50` (на сервері її немає — 5 за 10 хв).

## Заголовки публічних сторінок

Лендінг, сторінка запису й сторінка керування записом віддають `Content-Security-Policy` (арх. 11.12): JS і CSS лише з
того самого origin, Turnstile — з `challenges.cloudflare.com`, inline-код (стиль акценту, скрипт лайтбоксу) — лише
хешем того рядка, який контролер передав через `ContentSecurityPolicy::inlineStyle()`/`inlineScript()`,
`frame-ancestors 'none'`. Новий inline-фрагмент без цього браузер заблокує — Playwright `tests/e2e/security.spec.ts`
ловить будь-яке порушення CSP. З dev-сервером Vite (`--profile frontend`) політика не ставиться. Сторінки помилок (невідомий slug,
призупинений тенант, недійсне посилання `/b/{code}`, 429, 500) — українською з `resources/views/errors` і `resources/lang/uk/errors.php`
(не стандартні англійські Laravel; тест `ErrorPagesTest`). `GET /robots.txt` —
`Disallow: /api/` і карта сайту на домені `PUBLIC_BASE_URL`. Що налаштувати в Cloudflare, коли буде домен, — арх. 14.1.

## Керування записом за посиланням

`/b/{code}` (арх. 11.5, як реалізовано — 11.11): посилання з відповіді на запис (`manage_url`, кнопки «Змінити час» і
«Скасувати запис» на кроці «Готово»). Код — 12 символів, у БД лише SHA-256, діє до кінця візиту + 7 днів; тенант і запис
знаходить SECURITY DEFINER-функція `appointment_by_manage_code()` (middleware `tenant.manage_code`). Сторінка й API
(`/api/public/v1/b/{code}`: запис, `days`, `slots`, `cancel`, `reschedule`) не кешуються, не індексуються й не передають
адресу в Referer (`secret.url`); ліміт — 30 запитів за хвилину з IP на всі адреси `/b/{code}` (у dev і CI —
`PUBLIC_MANAGE_PER_MINUTE=300` для Playwright). Перенесення — лише час, серед вікон без самого запису; скасувати чи
перенести онлайн можна лише запис, що ще не почався. Острівець — `resources/js/booking/manage.tsx` (тексти —
`lang/uk-manage.ts`). Код у шляху маскує журнал доступу Caddy (`deploy/Caddyfile`) і `SecretRedactor`.

```sh
curl -s http://localhost:8080/api/public/v1/b/<code>                       # запис
curl -s 'http://localhost:8080/api/public/v1/b/<code>/slots?date=2026-12-08'   # вікна для перенесення
curl -s -H 'Content-Type: application/json' -d '{"start":"2026-12-08T12:00:00+02:00"}' http://localhost:8080/api/public/v1/b/<code>/reschedule
curl -s -X POST http://localhost:8080/api/public/v1/b/<code>/cancel
```

Playwright: `tests/e2e/manage.spec.ts` (перенесення, 409, скасування, 404) — запускається разом з рештою сценаріїв.

## CI локально

GitHub Actions (`.github/workflows/ci.yml`) виконують ті самі команди. З кореня репозиторію:

```sh
# build-ci-image
docker build -f docker/Dockerfile --target ci -t nails-server-ci:local .
export CI_IMAGE=nails-server-ci:local

# quality
docker run --rm "$CI_IMAGE" composer lint
docker run --rm "$CI_IMAGE" composer analyse
docker run --rm "$CI_IMAGE" php artisan ai:check-model-params --snapshot
docker run --rm "$CI_IMAGE" composer audit --locked
docker run --rm "$CI_IMAGE" npm run lint
docker run --rm "$CI_IMAGE" npm run typecheck
docker run --rm "$CI_IMAGE" npm test
docker run --rm "$CI_IMAGE" sh -c 'npm run build && npm run size -- --strict'

# tests (PostgreSQL 19.0 на tmpfs і обидва Redis — deploy/compose.ci.yaml; часті контрольні точки тримають inode-и й WAL
# tmpfs у межах, тож 8 процесів проходять і в Docker Desktop з VM 4 ГБ)
docker compose -f deploy/compose.ci.yaml run --rm ci \
  sh -c 'php artisan migrate --force --database=pgsql_migrator && vendor/bin/pest --parallel --testsuite=Unit,Feature'
docker compose -f deploy/compose.ci.yaml down -v

# arch
docker run --rm "$CI_IMAGE" vendor/bin/pest --testsuite=Arch

# openapi (Scramble читає схему моделей, тож потрібна мігрована БД з deploy/compose.ci.yaml)
docker compose -f deploy/compose.ci.yaml run --rm ci \
  sh -c 'php artisan migrate --force --database=pgsql_migrator && php artisan scramble:export --path=/tmp/openapi.json && diff -u openapi/openapi.json /tmp/openapi.json'
docker compose -f deploy/compose.ci.yaml down -v

# e2e-public (застосунок з образу ci на чистій БД з демо-тенантом + Playwright з образу mcr.microsoft.com/playwright; потрібен інтернет)
docker compose -f deploy/compose.ci.yaml --profile e2e run --rm e2e
docker compose -f deploy/compose.ci.yaml --profile e2e down -v

# octane-isolation-e2e (FrankenPHP з одним воркером з образу ci + Pest-набір OctaneIsolation: перемішані запити двох тенантів;
# потрібен інтернет — Turnstile з тестовими ключами)
docker compose -f deploy/compose.ci.yaml --profile isolation run --rm isolation
docker compose -f deploy/compose.ci.yaml --profile isolation down -v

# ai-evals-subset (ключа prod немає; застосунок у APP_ENV=eval + раннер promptfoo, ~50 кейсів; без ключа nonprod — заглушка;
# потрібен інтернет — npm ci раннера)
node evals/scripts/check-keys.mjs
docker compose -f deploy/compose.ci.yaml --profile evals run --rm evals
docker compose -f deploy/compose.ci.yaml --profile evals down -v

# build-push (у CI — лише з main, у ghcr.io/<owner>/nails-server:<sha>)
docker build -f docker/Dockerfile --target prod -t nails-server:prod-local .
```

## Структура

| Шлях | Що там |
|---|---|
| `docker/Dockerfile` | Образ застосунку, stages `base`, `dev`, `ci`, `prod` (+ `frontend`, `vendor`) |
| `docker/entrypoint.sh` | `php artisan optimize && exec "$@"` (у dev `optimize` пропускається) |
| `docker/postgres/` | Образ PostgreSQL 19.0 + pgBackRest 2.60.1; `initdb/01-roles.sql` — ролі БД і права (арх. 5.1) |
| `deploy/test/postgres-initdb/` | Лише dev і CI: тестові БД `nails_test` і шаблон `nails_test_template` |
| `app/Platform/Tenancy/` | Ядро тенантності (арх. 5.4): `TenantContext`, `TenantDb`, middleware `tenant.*`, `RunAsTenant`, RLS-макроси, запобіжник |
| `tests/Feature/Tenancy/` | Тести ізоляції арх. 5.7 п. 1–6: на тестових таблицях `rls_probe_*` (`tests/database/migrations`) і на всій справжній схемі — кожна тенантна таблиця (`TenantTablesIsolationTest`) і кожен маршрут (`ApiIsolationTest`) |
| `tests/Support/Isolation/` | Повна студія для тестів ізоляції (`TenantFixture`: рядки в кожній тенантній таблиці), матриця запитів до всіх маршрутів (`IsolationProbes`), пошук чужих позначок у відповідях (`IsolationCheck`), каталог тенантних таблиць (`TenantTables`). Нова тенантна таблиця — рядки у фікстурі, новий маршрут — запит у матриці |
| `tests/OctaneIsolation/` | E2E арх. 5.7 п. 7 проти FrankenPHP з `--workers=1` (CI-джоб `octane-isolation-e2e`, `deploy/compose.ci.yaml`, profile `isolation`); без `OCTANE_ISOLATION_URL` пропускається |
| `app/Modules/` | Бізнес-модулі (арх. 3.2): `Identity`, `Tenants`, `Catalog`, `Scheduling`, `Clients`, `Booking`, `Reporting`, `Billing`, `Notifications`, `Ops` |
| `app/Modules/Billing/` | Облік витрат (арх. 8.11): `CostMeter` (`Support/DatabaseCostMeter`, баланс — `Support/CreditBalances`), `CostEstimator`, `ModelCatalog`, `CreditUsage`; Actions ліміту, поповнення, факту, корекції, повернення, переходу періоду й довідників; `GET usage`; команди `credits:rollover`, `reports:usage-staff`, `fx:sync-nbu`, `openrouter:sync-models` (`Console/`) |
| `app/Modules/Ai/` | AI (арх. 8.12–8.15): агент майстра `Agent/` (хід `MasterTurn`, промпт `MasterPrompt`, інструменти `Tools/` — читання й пропозиції, чернетка плану `PlanDraft`, `ToolRefGuard`, `RelativeDateResolver`, картка `AnswerCard`, події `TurnEvents`), план дій `Plan/` (пункти й обробники типів `Items/`, пробний прогін і виконання `PlanRunner`, картка `CardRenderer`, відкат `PlanUndo`/`Inverses`) з Actions `UpdatePlanItem`, `ConfirmPlan`, `RejectPlan`, `UndoPlan`, задача `Jobs/RunMasterTurn`, прийом команди `Actions/StartMasterTurn`; шлюзи `AgentGateway`/`SttGateway` (`Support/OpenRouter*Gateway`, спільний запит STT — `Support/SttTranscriber`), заглушка `Stub/`, словник STT `Support/VocabularyBuilder`, голосові входи (`Actions/StoreVoiceInput`, `Support/VoiceRecognition`, диск `voice`), бенч `Bench/` і `Console/SttBenchCommand`, команди каталогу, ключів і звірки |
| `app/Modules/Messaging/` | Канали (арх. 13.6): контракт `ChannelDriver` і реєстр драйверів (`config/channels.php`), вебхук `Http/Controllers/ChannelWebhookController` (`routes/webhooks.php`, middleware `tenant.channel_account`), `Actions/{RecordInboundEvents, HandleInboundEvent, StoreChannelCredentials, ReencryptChannelSecrets, EraseIdentityConversations}`, задача `Jobs/ProcessInboundEvent`, стрічка розмови `Support/ConversationFeed`, моделі `ChannelAccount` (секрет — каст `EncryptedChannelSecret`), `Conversation`, `Message`, подія `MessageReceived`; скринька (арх. 13.7, задача 2.1.3): `Http/Controllers/Conversation{,Message}Controller`, `Actions/{SendStaffReply, ChangeConversationAiState, MarkConversationRead, RouteInboundMessage}`, задачі `Jobs/{RouteInboundMessage, DeliverConversationMessage}`, читання `Support/ConversationViews`, видимість `Support/ConversationAccess`, канали відповіді `Support/ReplyChannels`, доставка `Support/ReplyDelivery`, подія `ConversationChanged` |
| `app/Modules/Notifications/` | Стрічка майстра `staff_notifications` (`Actions/NotifyTenantOwners`), push (`Contracts/StaffPush`, до FCM — `Support/LogStaffPush`), алерти власнику системи (`Support/OwnerAlerts`), сповіщення про кредити (`Listeners/CreditAlerts`) |
| `database/migrations/` | Схема (арх. 4, 4.12); міграції запускаються лише під `nails_migrator` (`--database=pgsql_migrator`) |
| `tests/Feature/Schema/` | Обмеження схеми: перетин записів (`23P01`, два з'єднання), slug, правила запису, довідник тощо |
| `tests/Feature/Identity/` | Токен Sanctum із тенантом → `tenant.token` і перевірка членства |
| `app/Modules/Ops/` | Консоль оператора: `Console/OperatorCommand` (журнал `ops_audit_log`) і команди `tenant:create`, `tenant:staff:add`, `tenant:suspend`, `tenant:resume`, `auth:login-code`, `consent:publish`, `catalog:seed`, `names:seed`, `client:erase`, `demo:seed` (демо-записи — `Support/DemoAppointments`), `credits:set-allowance`, `credits:grant`, `credits:report` |
| `app/Modules/Scheduling/Availability/` | `AvailabilityEngine` (арх. 6.7, 6.8): робочий час — `EffectiveSchedule` (тижневий шаблон із винятками через `WorkIntervals`), зайнятість, сітка, хвіст, мінімальний час, горизонт, ущільнення (`Compaction`), комбо й додаткові (`SelectionCatalog`), «будь-який майстер», `recommended`; перевірка вибору — `BookingTargetResolver`; кеш для показу — `AvailabilityCache` (`AVAILABILITY_CACHE_TTL`); `StaffCalendar` для `GET calendar`; сітка слотів дня `StaffCalendarSlots` для `GET calendar/slots` (вікна рушія `STAFF` з причиною `NotOfferedReason`, арх. 7.24) |
| `app/Modules/Scheduling/Actions/` | Розклад (арх. 7.17): `SetWeeklyTemplate`, `CreateScheduleException`, `UpdateScheduleException`, `DeleteScheduleException` — lock розкладу, журнал, `calendar_version++`, подія `ScheduleChanged`; правила інтервалів і дат — `Support/ScheduleValidation`. Правила запису (арх. 7.18): `UpdateBookingRules`, `Create|Update|DeleteBookingRulesPeriod` — lock правил, журнал, `calendar_version++`, подія `BookingRulesChanged` → purge; правила на дату — `Support/EffectiveRules` |
| `app/Modules/*/Contracts/` | Контракти між модулями: `TenantDirectory`, `ServiceDirectory`, `StaffOccupancy`, `MemberDirectory`, `ClientDirectory`, `StaffAppointments`, `Availability`, `BookingTargets`, `BookingRules`, `ConsentTexts` (реалізації — у провайдерах модулів) |
| `routes/api.php`, `app/Modules/*/Http/` | API майстра `/api/v1` (арх. 7.12) і публічний API `/api/public/v1/{slug}` (арх. 7.13): контролери, запити, ресурси й коди помилок модулів |
| `app/Modules/Booking/Actions/` | `CreatePublicBooking` (публічний запис) і `CreateAppointment` (lock-и на всіх кандидатів, повторна перевірка без кешу, призначення майстра в `SAVEPOINT`, журнали; аудиторія `STAFF` — робочий час або `outside_hours`); запис майстром `CreateStaffAppointment`; дії `Confirm|Decline|Cancel|Complete|Reschedule|Restore|UpdateAppointment`, `MarkAppointmentNoShow` (спільні кроки — `Support/{AppointmentRows,StatusTransition,AppointmentSideEffects,SlotAlternatives}`); планувальник — `AutocompleteAppointments`, `FlagOverduePendingAppointments`, команда `Console/AutocompleteAppointmentsCommand`, задачі `Jobs/` (арх. 7.19) |
| `app/Modules/Clients/` | Клієнти (арх. 7.20): Actions `CreateClient`, `UpdateClient`, `Block|UnblockClient`, `MergeClients`, `RevertClientMerge`, `EraseClient`, `RememberClientAlias`, `RecordClientVisitStats`; читання й пошук — `Support/ClientViews` (+ `NameNormalizer`, `NameVariants`), видимість у студії — `Support/VisibleToActor`, права — `Policies/ClientPolicy`; подія `ClientsChanged` |
| `app/Modules/Reporting/` | Статистика (арх. 7.22): `GET stats/summary` (`Http/Controllers/StatsSummaryController`), контракт `Contracts/Statistics` → `Support/StatsSummaries`, права — `Policies/StatsPolicy`; агрегати записів — `Booking\Support\EloquentAppointmentStatistics` |
| `app/Modules/Catalog/` | Довідник і послуги (арх. 7.16): Actions `CreateService`, `UpdateService`, `DeleteService`, `Set{ComboItems,ServiceAddons,ServiceAliases,StaffServices}`, читання `Support/ServiceViews`, `ServiceDirectory::forStaff()` (serviceSpec майстра), подія `ServicesChanged` |
| `app/Platform/Http/` | `problem+json` (`ProblemDetails`, `ProblemRenderer`, `Problems/ApiProblem`), `api.version` (426), `idempotent` (`Middleware/EnsureIdempotency`), `if.match` (`Middleware/RequireIfMatch`), ліміти арх. 7.10 (`RateLimits`), `LocalDateRangeRequest`, розширення Scramble (`OpenApi/`) |
| `app/Platform/EdgeCache/` | Purge HTML публічних сторінок за URL: `CloudflareEdgeCache` / `NullEdgeCache`, задача `PurgeEdgeCache` |
| `app/Platform/Realtime/`, `config/realtime.php` | Realtime (арх. 7.7): токени Mercure (`MercureTokens`), топіки, `MercurePublisher` / `NullRealtimePublisher`, задача `PublishRealtimeUpdate`, директиви хаба (`MercureHub`); слухачі `calendar.changed` — `Booking\Listeners`, `Scheduling\Listeners` |
| `evals/` | Evals агента майстра (арх. 8.17): датасети, фікстури кабінетів, базова точність, конфігурація promptfoo, раннер і звіт (`evals/README.md`); ендпоінт — `routes/internal.php` (лише `APP_ENV=eval`), сервер — `app/Modules/Ai/Evals`, кабінети — `Ops/Support/EvalFixtureBuilder` |
| `docs/` | Висновки спайків сервера (`spike-1.1.S1.md` — Mercure, `spike-1.1.S2.md` — OpenRouter без ключа), бенч STT (`stt-bench.md` — набір фраз, запуск, метрики) |
| `app/Platform/Security/` | `SecretRedactor` — маскування телефонів, токенів і кодів у журналах (tap у `config/logging.php`) і `SentryScrubber` для Sentry; секрети каналів — `ChannelSecretsEncrypter`, `Casts/EncryptedChannelSecret`, `ChannelSecret`, перевірка ключа на старті `ChannelSecretsKeyCheck`; `Turnstile/TurnstileVerifier` — siteverify |
| `app/Platform/Tenancy/TenantLocks.php` | Advisory-lock запису, розкладу й правил (арх. 6.5) |
| `tests/Feature/PublicApi/`, `tests/Support/Concurrency/` | Тести публічного API; гонки — справжні паралельні запити окремими процесами PHP |
| `openapi/openapi.json` | Згенерований контракт API (`php artisan scramble:export`, CI-джоб `openapi`) |
| `routes/public.php`, `resources/views/public/` | Публічні сторінки клієнтів (група `public` без сесії й cookies): `/{slug}` (лендінг, `Tenants\Http\Controllers\LandingPageController`), `/{slug}/book` (`Booking\Http\Controllers\BookingPageController`), `/b/{code}` (керування записом, `Booking\Http\Controllers\ManagePageController`), `/sitemap.xml` |
| `app/Modules/Tenants/` (лендінг) | Лендінг і портфоліо (арх. 7.23): Actions `UpdateLandingDraft`, `PublishLanding`, `SetLandingPhoto`, `Add|Update|DeletePortfolioItem`, `ReorderPortfolio`, `CompleteLandingImage`; задача `Jobs/ProcessLandingImage` (черга `media`); `Support/{LandingRows,LandingViews,LandingMedia,LandingPageView,AccentColor}`; події `LandingPublished`, `LandingChanged`, `TenantSlugChanged` → purge |
| `app/Platform/Media/` | Варіанти фото (`ImageProcessor`, Intervention Image 4 з GD): WebP без метаданих, OG 1200×630 |
| `resources/js/booking/`, `resources/css/public.css` | Острівець запису (Preact, TSX; тексти — `lang/uk.ts`, unit-тести — `*.test.ts`) і тема Tailwind публічних сторінок |
| `tests/e2e/`, `playwright.config.ts` | Playwright: потік запису в мобільному viewport (CI-джоб `e2e-public`) |
| `scripts/island-size.mjs` | Розмір JS острівців після збірки (`npm run size`, у CI — `--strict`) |
| `scripts/measure-lcp.mjs` | LCP публічних сторінок у профілі «середній Android у 4G» (`npm run lcp -- /demo /demo/book`) |
| `resources/lang/uk/{problems,validation,auth,booking}.php` | Заголовки помилок API, повідомлення валідації, тексти входу й публічного запису |
| `resources/lang/uk/{billing,notifications}.php` | Тексти звіту про витрати й сповіщень майстру (лише відсотки) та алертів власнику системи |
| `database/seeders/data/catalog_uk.php` | Стандартний довідник послуг для `catalog:seed` (арх. 4.3.1) |
| `database/seeders/data/name_variants_uk.php` | Розмовні й російські форми жіночих імен для `names:seed` (пошук клієнтів, арх. 8.5.5) |
| `resources/legal/{locale}/{kind}/{version}.md` | Тексти згоди й політики для `consent:publish` (один файл — одна версія) |
| `deploy/compose.yaml` | Базовий стек: `app`, `horizon`, `scheduler`, `migrate` і `ops` (profile `tools`), `postgres`, `redis-queue`, `redis-cache` |
| `deploy/compose.dev.yaml` | Dev-оверлей: bind mount, `setup`, знижені ліміти, `vite`, `tunnel` |
| `deploy/compose.ci.yaml` | Сервіси CI-джобів `tests`, `openapi`, `e2e-public` (profile `e2e`) і `octane-isolation-e2e` (profile `isolation`) |
| `deploy/Caddyfile` | FrankenPHP/Caddy: роутинг за хостом, `/media/*`, адмінка |
| `deploy/env/*.env.example` | Зразки env-файлів сервера (самі файли — права 600, поза git) |
| `config/horizon.php` | Supervisor-и й черги (арх. 9.4) |
| `renovate.json` | Оновлення залежностей з ручним рев'ю |

## Версії

Усі версії точні: `composer.json`/`composer.lock`, `package.json`/`package-lock.json`, базові образи
за digest, дії GitHub Actions за SHA. Оновлення пропонує Renovate; плаваючих тегів немає.
