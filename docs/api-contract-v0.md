# Контракт API майстра v0 з боку Android

**Стан на 2026-12-07.** Серверні задачі 1.1.8 (API майстра v0), 1.2.7 (HTTP-платформа) і 1.2.12 (профіль тенанта) завершено. Розклад і записи застосунку (задача 1.4.2) читають і змінюють записи через API 1.2.4–1.2.6 (арх. 6.8, 7.19, 7.20) — розділ «Записи, вікна, послуги, клієнти» нижче. Екрани клієнтів (1.4.3) — розділ «Клієнти». Послуги, графік і правила запису (1.4.4, API 1.2.1–1.2.3, арх. 7.16–7.18) — розділ «Послуги, графік, правила». Сітка слотів дня (1.4.13, арх. 7.24 і 10.23: сервер і застосунок) — розділ «Сітка слотів дня». Повний контракт задає сервер:
- `nails-server/openapi/openapi.json` (генерує Scramble, CI-джоб `openapi`);
- архітектура, розділи 7.12 (API v0), 7.14 (HTTP-платформа), 7.15 (профіль і «Поділитись»).

Тут описано лише те, що з цього контракту читає застосунок і як він реагує. Перший варіант документа писався до сервера, за припущеннями. Відповіді нижче звірено з dev-сервером 2026-12-06 і з кодом і тестами сервера після 1.2.7 (2026-12-07): форма `POST /auth/token`, `GET /me` і `GET /appointments` не змінилась.

Відповіді сервера лежать у фікстурах `core/network/src/test/resources/server-v0/` (звідки кожна — README там же). `ServerContractV0Test` проганяє їх крізь увесь мережевий шар. Якщо сервер зміниться, треба оновити фікстури й правити `core/network/src/main/kotlin/ua/nails/core/network/model/Dtos.kt` разом із тестами `MasterNetworkDataSourceTest` і `ServerContractV0Test`.

**`AppointmentResource.items`** — масив об'єктів `{service_id, name, kind, duration_min, price_amount}` (`AppointmentResource::toArray()`, фікстури `appointments_page*_200.json`). Розбіжність `openapi.json`, де до 1.2.5 ці елементи були описані як рядки, виправлено на сервері в задачі 1.2.5 (арх. 7.12): схема збігається з відповідями.

## Загальне

- **Базовий URL** — параметр збірки (`nails.apiBaseUrl.*` у `gradle.properties`), шляхи відносні: `api/v1/...`.
- **Заголовки кожного запиту:**
  - `Accept: application/json`;
  - `X-App-Version: <versionCode>` — ціле число (`1`, `2`, …), що зростає з кожною збіркою. Збірка, старша за `MIN_APP_VERSION` сервера, отримує `426` з `code: app_update_required`;
  - `Authorization: Bearer <token>` — для всіх запитів, коли майстер увійшов.
- **Обгортка `data`.** Сервер загортає кожен ресурс у `{"data": {...}}`. Застосунок приймає і форму без обгортки.
- **Список** — курсорна пагінація Laravel: `{"data": [...], "links": {...}, "meta": {"path", "per_page", "next_cursor", "prev_cursor"}}`. Застосунок читає лише `data` і `meta.next_cursor`.
- **Невідомі поля ігноруються,** невідомий `status` запису показується нейтрально. Ідентифікатори — рядки (uuid).
- **Час:** моменти — ISO 8601 у зсуві часового поясу тенанта (`2026-12-07T09:00:00+02:00`); дати — `YYYY-MM-DD`.
- **Гроші:** ціле число копійок + `currency` (якщо `currency` немає — `UAH`).

## Помилки (`application/problem+json`)

```json
{"type": "about:blank", "title": "Неправильний номер телефону або код.", "status": 422, "code": "login_code_invalid",
 "errors": {"code": ["Неправильний номер телефону або код. Попросіть новий код, якщо цей уже використано чи прострочено."]}}
```

Застосунок розрізняє помилки за HTTP-статусом і полем `code`, а не за текстом `title`. Мережевий шар кладе їх в `ApiError` (`Network`, `Unauthorized`, `UpdateRequired`, `RateLimited`, `Http`, `Unexpected`); `Problem` зберігає `code`, `errors` (поля) і всі інші члени як `extensions` (`alternatives` для `slot_taken`, `contacts` для `contact_master`, `min_app_version` для 426). Каталог кодів, на які реагує застосунок, — `ProblemCode`. Загальний текст для будь-якого екрана дає `ApiError.toUserError()` (`:core:ui`).

| Відповідь | Що робить застосунок |
|---|---|
| `401` | Якщо запит ішов із токеном — забуває сесію й кеш акаунта, повертає на «Вхід» |
| `403` з `code: no_active_membership` на `POST /auth/token` | «У цього номера немає доступу до жодного кабінету…» (код правильний, але активного членства немає) |
| `403` без відомого `code` (наприклад, HTML-сторінка Cloudflare) | На вході — «Сервер тимчасово недоступний»; на інших екранах — «Недостатньо прав для цієї дії» |
| `422` (`login_code_invalid`, `validation_failed`) на вході | «Неправильний номер або код»; поле з `errors.phone` / `errors.code` підсвічується |
| `412` `version_mismatch` (PATCH чи дія із застарілим `If-Match`, 1.2.7) | «Дані вже змінилися. Оновіть екран і спробуйте ще раз»; екран перечитує ресурс |
| `422` `invalid_status_transition`, `409` `conflict` (дія із записом, 1.2.5) | «Запис уже змінився, тож дію не виконано…»; деталі перечитуються (`appointment_status` читається) |
| `409` `slot_taken` (запис чи перенесення) | Форма показує «Цей час уже зайнято» і до трьох вікон з `alternatives` |
| `422` `outside_hours_confirmation_required` | Діалог «Поза робочим графіком. Записати все одно?» → той самий запит з `outside_hours: true` (новий `Idempotency-Key`: тіло інше) |
| `428` `precondition_required` (PATCH без `If-Match`, 1.2.7) | Помилка самого застосунку: «Сервер тимчасово недоступний», ніколи не провина користувача |
| `426` або `code: app_update_required` | Увесь застосунок показує лише «Оновіть застосунок» з переходом у Google Play (`min_app_version` читається) |
| `429` (`too_many_requests`; 300/хв на токен з 1.2.7) | «Забагато спроб» / «Забагато запитів» (заголовок `Retry-After` читається) |
| Немає відповіді (мережа, тайм-аут) або `502`, `504`, `520`–`530` (Cloudflare не дістався до сервера) | Застосунок офлайн: банер «Офлайн», лише читання; повтор, коли повернеться мережа, і періодично (15 с → 2 хв) |
| `5xx`, тіло не JSON | «Сервер тимчасово недоступний» |

Неправильний код, невідомий номер і вимкнений користувач дають ту саму відповідь `422 login_code_invalid`, тож вхід не розкриває зареєстровані номери.

**Заголовки для наступних ендпоінтів (1.2.7):** PATCH — `If-Match: <version>` з поля `version` останньої відповіді (`HEADER_IF_MATCH`); створення запису майстром, відповідь у розмові й підтвердження плану агента — `Idempotency-Key: <uuid>` (`HEADER_IDEMPOTENCY_KEY`): новий на кожну дію користувача, той самий — на повтор після обриву; повтор має заголовок відповіді `Idempotent-Replayed: true`.

## Ендпоінти

### `POST /api/v1/auth/token`

Запит:
```json
{"phone": "+380671234567", "code": "123456", "device_id": "<uuid на встановлення>", "device_name": "Google Pixel 8"}
```
`tenant_id` не надсилається: сервер бере найстаріше активне членство (вибір тенанта — задача 1.4.8). Код — 6 цифр (`auth:login-code`, згодом SMS).

Відповідь `201`:
```json
{"data": {"token": "<uuid>|<секрет>", "token_type": "Bearer", "expires_at": "2027-03-06T08:22:51+02:00", "tenant_id": "…"}}
```
Застосунок читає `token` і `expires_at`. Строк дії — 90 днів, ковзний: сервер сам продовжує його під час роботи (арх. 7.12).

### `POST /api/v1/auth/logout`

Bearer. Відповідь `204` без тіла. Помилка мережі не заважає виходу: локально токен видаляється завжди.

### `GET /api/v1/me`

```json
{"data": {
  "user": {"id": "…", "name": null, "phone": "+380501111111"},
  "tenant": {"id": "…", "name": "Майстер Альфа", "slug": "alpha", "mode": "solo", "timezone": "Europe/Kyiv", "currency": "UAH"},
  "role": "owner",
  "staff_id": "…",
  "staff": [{"id": "…", "display_name": "Майстер Альфа"}]
}}
```
`mode`: `solo` | `studio`; `role`: `owner` | `master`. `user.name` буває `null` (тенант із `tenant:create` без `--owner-name`). Застосунок зберігає (зашифровано) ім'я, телефон, назву тенанта, пояс, `mode`, `role`, `staff_id` і `staff[]`: з них будується `TenantUi` (елементи студії лише для власника студії, арх. 10.8), тож він правильний і без мережі. `GET /me` перечитується після входу, на старті застосунку, при поверненні на передній план і після повернення мережі. Невідомі `mode`/`role` дають менший інтерфейс (`solo`, `master`). `tenant.currency` поки не читається. Часовий пояс тенанта визначає, що таке «сьогодні» і в якому поясі показувати час. Без `timezone` — `Europe/Kyiv`.

### `GET /api/v1/calendar?from=YYYY-MM-DD&to=YYYY-MM-DD`

Джерело «Сьогодні» (і «Тижня» в 1.4.2) з задачі 1.4.1: відповідь кешується в Room (арх. 10.7). `from`/`to` — включні дати в поясі тенанта, не більше 42 днів (`MasterNetworkDataSource.MAX_CALENDAR_DAYS`; більший період застосунок не надсилає). `staff` застосунок не передає: власник отримує всіх активних майстрів, майстер студії — себе, а фільтр за майстром робиться на клієнті.

```json
{"data": {
  "from": "2026-12-06", "to": "2026-12-07", "timezone": "Europe/Kyiv", "calendar_version": 0,
  "days": [
    {"date": "2026-12-06", "staff": [{"staff_id": "…", "work_intervals": [], "breaks": [], "appointments": []}]},
    {"date": "2026-12-07", "staff": [{"staff_id": "…",
      "work_intervals": [{"start": "2026-12-07T09:00:00+02:00", "end": "2026-12-07T13:00:00+02:00"}, {"start": "2026-12-07T14:00:00+02:00", "end": "2026-12-07T18:00:00+02:00"}],
      "breaks": [{"start": "2026-12-07T13:00:00+02:00", "end": "2026-12-07T14:00:00+02:00"}],
      "appointments": [{"id": "…", "status": "confirmed", "starts_at": "2026-12-07T10:00:00+02:00", "ends_at": "2026-12-07T11:30:00+02:00",
                        "buffer_before_min": 0, "buffer_after_min": 15, "client_name": "Ірина", "service_names": ["Манікюр"]}]}]}
  ]
}}
```
Застосунок читає всі поля. Майстер є в дні й тоді, коли це вихідний (порожній `work_intervals`). Скасованих і відхилених записів у календарі немає. Ціни й телефону клієнта календар не віддає: картка в «Сьогодні» показує час, клієнта, послуги й статус, решта — у деталях запису (1.4.2). Порожній `client_name` показується як «Клієнт без імені». Відповідь замінює в кеші весь запитаний період: записи, яких сервер більше не повертає, зникають.

### `GET /api/v1/appointments?from=YYYY-MM-DD&to=YYYY-MM-DD[&status[]=…][&staff=…]&per_page=100[&cursor=…]`

Онлайн-список (`AppointmentsRepository`) для екрана «Записи» і банера «Очікують підтвердження» (1.4.2); «Сьогодні» читає календар. `from` і `to` — включні дати в поясі тенанта, не більше 366 днів (`MAX_APPOINTMENT_DAYS`); у список потрапляють записи, що **починаються** в період, за часом початку. Застосунок іде за `meta.next_cursor`, доки він не стане `null` (не більше 20 сторінок по 100). `status[]` — статуси фільтра «Записів», `staff` — чип майстра власника студії.

```json
{
  "data": [{
    "id": "…",
    "staff_id": "…",
    "status": "confirmed",
    "source": "web",
    "starts_at": "2026-12-07T09:00:00+02:00",
    "ends_at": "2026-12-07T10:30:00+02:00",
    "buffer_before_min": 0,
    "buffer_after_min": 15,
    "client": {"id": "…", "display_name": "Ірина", "phone": "+380671234567"},
    "client_name_snapshot": "Ірина",
    "items": [{"service_id": "…", "name": "Манікюр із покриттям гель-лаком", "kind": "main", "duration_min": 90, "price_amount": 65000}],
    "total_duration_min": 90,
    "total_price_amount": 65000,
    "final_price_amount": null,
    "currency": "UAH",
    "client_comment": null,
    "staff_note": null,
    "version": 1
  }],
  "links": {"first": null, "last": null, "prev": null, "next": null},
  "meta": {"path": "https://api.example.ua/api/v1/appointments", "per_page": 50, "next_cursor": null, "prev_cursor": null}
}
```
Застосунок вимагає лише `id`, `starts_at`, `ends_at`, а читає й решту полів `AppointmentResource` (арх. 7.12, 7.19): `staff_id`, `source`, `client` (`id`, `display_name`, `phone`), `client_name_snapshot`, `items[]` (`service_id`, `name`, `kind`, `duration_min`, `price_amount`), `total_duration_min`, `total_price_amount`, `final_price_amount`, `currency`, `client_comment`, `staff_note`, `outside_hours`, `referral_src`, `confirmed_at`, `cancelled_at`, `cancelled_by`, `cancel_reason`, `version`. `status`: `pending` | `confirmed` | `completed` | `cancelled` | `declined` | `no_show`. Ім'я клієнта береться з `client.display_name`, інакше з `client_name_snapshot`.

### Записи, вікна, послуги, клієнти (задача 1.4.2)

Відповіді записано з локального сервера у фікстури (`appointment_200.json`, `appointment_create_201.json`, `availability_200.json`, `services_200.json`, `clients_search_200.json`, проблеми 409/422) і прогнано `ServerContractV0Test`; уся послідовність дій проти справжнього сервера — `LiveServerCheckTest` (README, «Перевірка проти сервера»).

| Запит | Що надсилає застосунок | Що читає |
|---|---|---|
| `GET /appointments/{id}` | — | Запис з усіма полями (деталі) |
| `POST /appointments` | `Idempotency-Key` (новий на інший запит, той самий на повтор того самого після обриву); `client_id` або `client {name, phone?}`, `service_id`, `addon_ids?`, `staff_id?` (лише власник студії), `start` (`2026-12-08T10:15:00+02:00`), `outside_hours?` (лише `true` після підтвердження), `notify_client`, `staff_note?` | 201 — запис; 409 `slot_taken` + `alternatives`; 422 `outside_hours_confirmation_required`; 422 `validation_failed` з `errors` (`client.name`, `client.phone`, `start`…) |
| `PATCH /appointments/{id}` | `If-Match: version`; `staff_note` (порожній рядок прибирає нотатку) або `final_price_amount` | Запис після зміни |
| `POST /appointments/{id}/confirm`, `/decline` | `If-Match: version`; `{notify_client}` | Запис після дії; 412, 422 `invalid_status_transition` |
| `POST /appointments/{id}/cancel` | `If-Match`; `{reason: client_cancelled \| master_unavailable \| other, notify_client}` | те саме |
| `POST /appointments/{id}/complete` | `If-Match`; `{final_price_amount}` (за замовчуванням — сума запису) | те саме |
| `POST /appointments/{id}/no-show` | `If-Match`, без тіла | те саме |
| `POST /appointments/{id}/reschedule` | `If-Match`; `start`, `staff_id` (лише якщо власник обрав іншого), `service_id` + `addon_ids` (лише якщо вибір змінено; `addon_ids: []` прибирає додаткові), `outside_hours?`, `notify_client` | Запис; 409 з альтернативами; 422 поза графіком |
| `GET /availability?service&addons[]&staff&from&to[&exclude_appointment_id]` | Один день; `staff` — лише власник студії (майстер чи `any`), інакше параметра немає; у формі перенесення — `exclude_appointment_id` = цей запис (сервер з 2026-12-07): його власний час теж вільний | `staff[]` (тривалість і ціна майстра), `days[].slots[]` (`start`, `end`, `recommended` — зірка, `staff_ids`); невидимий учаснику запис — 422 `errors.exclude_appointment_id` |
| `GET /services` | — | `id`, `kind`, `name`, `duration_min`, `price_amount`, `price_is_from`, `is_active`, `position`, `addon_ids` |
| `GET /clients?q=…&per_page=10` | Від двох символів, через 300 мс після введення | `id`, `display_name`, `phone`, `is_blocked`, `visits_count` |

`notify_client` сервер поки лише зберігає (повідомлення клієнтам — етап 2); застосунок так і пояснює під прапорцем.

### Клієнти (задача 1.4.3)

Відповіді записано з окремого локального стека сервера (`main` 5c00fa8) у фікстури `clients_page_200.json`, `clients_search_lena_200.json`, `client_200.json`, `client_history_200.json`, `client_create_201.json`, `client_update_200.json`, `client_block_200.json`, `client_merge_201.json`, `client_merge_revert_200.json`, `problem_422_client_phone_taken.json`, `problem_422_merge_already_reverted.json` і прогнано `ServerContractV0Test`; уся послідовність проти справжнього сервера — `LiveServerCheckTest` (другий тест). Картка клієнта — `ClientResource` (арх. 7.20): застосунок читає всі поля.

| Запит | Що надсилає застосунок | Що читає |
|---|---|---|
| `GET /clients?per_page=50&cursor&blocked=1` | Список за ім'ям; `cursor` — `meta.next_cursor` попередньої сторінки; `blocked=1` — фільтр «Чорний список» | `data[]` — картки, `meta.next_cursor` |
| `GET /clients?q=…&per_page=50` | Пошук від двох символів, через 300 мс, текст як є («Лєна»); без `cursor` | Одна сторінка найкращих збігів (`next_cursor` не читається) |
| `GET /clients/{id}` | — | Картка; 404 — об'єднано з іншим, стерто або не видно |
| `POST /clients` | `display_name`, `phone?` (E.164), `notes?` | 201 — картка; 422 `errors.display_name|phone|notes` (зайнятий номер — `errors.phone`) |
| `PATCH /clients/{id}` | `If-Match: version`; лише змінені `display_name`, `phone`, `notes` (порожній рядок прибирає телефон чи нотатки) | Картка; 412 `version_mismatch`; 422 полів |
| `POST /clients/{id}/block` | `{reason?}` (порожня причина не надсилається), лише власник | Картка з `is_blocked`, `blocked_at`, `blocked_reason`, `blocked_by`; 403 майстру студії |
| `POST /clients/{id}/unblock` | Без тіла, лише власник | Картка |
| `GET /clients/{id}/history?per_page=20&cursor` | Курсор — як у списку | `data[]` — записи (`AppointmentResource`, як у «Записах»), від найновішого |
| `POST /clients/merge` | `{from_client_id, into_client_id}`, лише власник | 201 — `id` склейки, `created_at`, `reverted_at`, `from_client`, `into_client`; 422 `errors.from_client_id|into_client_id` |
| `POST /client-merges/{id}/revert` | Без тіла, лише власник | Та сама форма з `reverted_at`; 422 `errors.merge` (уже роз'єднано, клієнтів змінили, номер зайнятий); 404 |

Списку склейок клієнта в API немає: `id` склейки застосунок бере з відповіді `POST /clients/merge` і зберігає на пристрої (арх. 10.15).

### Послуги, графік, правила (задача 1.4.4)

Записано з окремого локального стека сервера (`main` 0376557) — фікстури в README фікстур. Тіла з явними `null` (PATCH послуги, винятку й періоду, PUT загальних правил) збираються вручну як `JsonObject`: налаштування JSON застосунку (`explicitNulls = false`) інакше викидали б `null`, а для сервера `null` означає «очистити» / «як у загальних правилах» / «безстроково».

| Запит | Що надсилає застосунок | Що читає |
|---|---|---|
| `GET /catalog/services` | — | Категорії `{id, code, name, services[{id, code, name, default_kind, synonyms}]}`; пошук у формі — на пристрої за назвою й синонімами |
| `GET /services` | — | Уся `ServiceResource`: ще `description`, `catalog_service_id`, `catalog_category_id`, `buffer_before_min`, `buffer_after_min`, `is_bookable_online`, `combo_item_ids`, `aliases`, `version` |
| `GET /services/{id}` | — | Послуга (лише після 412, щоб узяти нову `version`) |
| `POST /services` | `kind`, `name`, `catalog_service_id` або `catalog_category_id?` (для позиції довідника категорія не надсилається), `description?`, `duration_min`, `price_amount`, `price_is_from`, `buffer_after_min?`, `is_bookable_online`, `is_active`, `combo_item_ids` (комбо), `addon_ids?`, `aliases?` | 201 — послуга; 422 `errors.*`. Ідемпотентності немає (арх. 7.8) |
| `PATCH /services/{id}` | `If-Match: version`; лише змінені поля; `description: null` і `buffer_after_min: null` очищають, `catalog_category_id` — лише своєї послуги | Послуга; 412; 422 |
| `PUT /services/{id}/combo-items`, `/addons`, `/aliases` | Список цілком (`[]` прибирає додаткові) | Послуга (нова `version`); 422 `errors.combo_item_ids` (менше двох) |
| `DELETE /services/{id}` | — | 204; 409 `service_in_use` з `combos[{id, name}]` |
| `GET /staff/{id}/services` | Лише власник студії, для кожного майстра з `GET /me` | Кожна жива послуга: `{service_id, is_enabled, price_amount?, duration_min?}` |
| `PUT /staff/{id}/services` | `{services: [...]}` — налаштування майстра цілком, лише відмінні від типового | Той самий список |
| `GET /staff/{id}/schedule/templates` | Свій `staff_id` (з `GET /me`) або обраного майстра (власник студії) | Чинна й майбутні версії `{id, valid_from, valid_to?, intervals[{weekday, start, end, kind}]}` |
| `PUT /staff/{id}/schedule/templates` | `valid_from` (не надсилається, якщо сьогодні), `intervals` цілком: робота, потім перерви, за днем тижня; кінець може бути `24:00` | Версії після зміни; 422 `errors.intervals.N[.start\|end\|kind\|weekday]`, `errors.valid_from` — застосунок показує їх під рядком, надісланим N-м |
| `GET /staff/{id}/schedule/exceptions?from&to` | Сьогодні … +365 днів | Винятки `{id, date_from, date_to, mode, note?, source, intervals[{weekday: null, …}], created_at, version}` |
| `POST`, `PATCH /staff/{id}/schedule/exceptions[/{id}]` | Усі поля винятку (`note: null` прибирає примітку; `intervals: []` для вихідного); PATCH — з `If-Match` | Виняток; 412; 422 `errors.date_from|date_to|mode|note|intervals.N` |
| `DELETE /staff/{id}/schedule/exceptions/{id}` | — | 204 (404 вважається «вже видалено») |
| `GET /booking-rules` | — | Загальні правила з `version` |
| `PUT /booking-rules` | Усі поля, `slot_step_minutes` — навіть `null` («впритул»); `version` не надсилається | Правила; 403 майстру студії; 422 полів |
| `GET /booking-rules/periods` | — | Періоди `{id, date_from, date_to?, правила або null, version}` |
| `POST`, `PATCH /booking-rules/periods[/{id}]` | Дати й кожне правило періоду, `null` — «як у загальних правилах», `date_to: null` — безстроково; PATCH — з `If-Match` | Період; 422 `errors.date_from` (перетин періодів), `errors.rules` (жодного правила) |
| `DELETE /booking-rules/periods/{id}` | — | 204 |

Зміна графіка (шаблон чи виняток) після успіху перечитує у фоні кешовані дні «Сьогодні» й «Тиждень», яких вона торкається (`GET /calendar`, від сьогодні до +62 днів, частинами по 42 дні). Кеш вікон самого сервера інвалідується `calendar_version` (арх. 6.8): `LiveServerCheckTest` перевіряє, що сторінка запису бачить кожну зміну одразу.

### «Поділитись» (задача 1.4.10)

| Запит | Що надсилає застосунок | Що читає |
|---|---|---|
| `GET /tenant/share` | — (кожне відкриття листа «Поділитись») | `booking_url` (`src=link`), `qr_url` (`src=qr`), `instagram_bio_url` (`src=ig`), `landing_url`, `qr_caption`, `telegram {url, username, has_main_web_app, status}` (до етапу 2 — `null`), `instagram {url, username}` і `viber {url}` (`null`, якщо не заповнено в профілі) |

Остання відповідь зберігається на пристрої (DataStore, `share.json`, з ключем сесії, що її завантажила), тож лист і QR-код працюють без мережі; вихід і 401 її стирають. QR будує застосунок (ZXing) з `qr_url`. Мітка `src` іде зі сторінки запису в `POST /bookings` і далі в `referral_src` та статистику джерел — `LiveServerCheckTest` проходить цей ланцюжок для `qr`, `link` і `ig`.

### Realtime (задача 1.4.7)

| Запит | Що надсилає застосунок | Що читає |
|---|---|---|
| `POST /realtime/token` | — (перед кожним підключенням, лише поки застосунок на передньому плані, майстер увійшов і є мережа) | `token` (JWT підписника хаба), `expires_at`, `subscribe_url` (хаб із матчерами, які дозволяє токен); `topics` не читає. 403 (`tenant_suspended`, `forbidden`), 401 і 426 зупиняють спроби до наступного входу чи повернення на передній план |
| `GET <subscribe_url>` (SSE хаба Mercure, не API) | `Authorization: Bearer <token з POST /realtime/token>` (не токен Sanctum), `Accept: text/event-stream`; без `X-App-Version` | `event: calendar.changed`, `data: {"from":"Y-m-d","to":"Y-m-d"\|null}` → перечитування відкритого екрана, якщо дати його стосуються; інші типи подій (`conversation.message`, `notification.created`) стають сигналами для своїх екранів, події агента ігноруються. Heartbeat-коментар `:` кожні 25 с; `readTimeout` клієнта — 60 с |

Хаб закриває потік на 80–100 % залишку строку токена: тоді застосунок одразу бере новий токен. 401 хаба — новий токен одразу (удруге поспіль — з паузою); обрив чи інша відмова — паузи 1, 2, 4… до 60 с (±20 %). Історії в хаба немає, тож потік, відкритий знову після обриву, перечитує відкритий екран повністю.

### Профіль, лендінг, статистика (задача 1.4.5)

| Запит | Що надсилає застосунок | Що читає |
|---|---|---|
| `GET /tenant` | — | `slug`, `name`, `city`, `address`, `address_precision`, `contacts {phone_public, instagram_username, viber_url}`, `version` (`lat`/`lng` читає, але не змінює) |
| `PATCH /tenant` | Лише змінені поля з `If-Match`; явний `null` очищає поле, у `contacts` — прибирає контакт; `slug` — з екрана «Лендінг» | Профіль після зміни; 422 `errors.<поле>` (`contacts.instagram_username` тощо) — під полем; 412 — перечитати, введене лишається; майстру студії — 403 (екран лише читає) |
| `GET /tenant/landing` | — | Чернетку: `accent_color`, `accent_presets`, `headline`, `about`, `hero`/`avatar` (`status`, `thumbnail_url`), `contacts [{kind, visible, filled}]`, `services`, `blocks`, `indexable`, `published_at`, `has_unpublished_changes`, `url` |
| `PUT /tenant/landing` | Уся редагована частина: кожен ключ, тексти — явний `null`; контакти й послуги — у порядку показу | Чернетку; 422 `errors.accent_color` / `headline` / `about` — під полем, решта — текстом |
| `POST /tenant/landing/publish` | — (незбережене спершу зберігається `PUT`) | Чернетку з новим `published_at` |
| `POST`, `DELETE /tenant/landing/photos/{hero\|avatar}` | Multipart `photo`: JPEG, зроблений на телефоні (до 2560 пікселів, без EXIF; HEIC стає JPEG) | Чернетку; фото `processing` — перечитати кожні 3 с, поки екран видно |
| `GET /portfolio`, `POST /portfolio` (multipart `photo`, `caption?`), `PATCH /portfolio/{id}` (`If-Match`, `caption`), `DELETE /portfolio/{id}`, `PUT /portfolio/order {ids}` | Фото по одному; новий порядок — усі `id` | Фото в порядку показу; 31-ше — 422 `photo`; 404 на видалення — уже видалено |
| `GET /stats/summary?from&to[&staff]` | Тиждень, місяць чи рік (≤ 366 днів); `staff` — лише власник студії | Записи за статусами, `cancellations.by_client/by_staff/by_other`, `revenue_amount`, `average_check_amount`, `top_services`, `sources [{source, referral_src}]` (`qr`, `link`, `ig` — окремі рядки), `clients.new/returning` |
| `GET /usage` (1.5.1) | — | `remaining_percent`, `state`, `period_ends_on`, `ai_daily_limit_reached`; немає відповіді (офлайн, старий сервер) — рядок кредитів не показується |

`403 tenant_suspended` будь-якого запиту — «Кабінет призупинено. Зверніться до адміністратора сервісу.» (`UserError.Suspended`), на вході — окремий текст.

### Режим роботи й майстри (виправлення після приймання віхи 1.4)

Фікстури `staff_200.json`, `staff_update_200.json`, `problem_422_staff_is_active.json`, `tenant_mode_200.json`, `problem_422_mode_solo.json` записано з локального сервера й прогнано `ServerContractV0Test`; проти справжнього сервера — `LiveServerCheckTest.theModeAndTheMastersWorkAgainstTheServer`.

| Запит | Що надсилає застосунок | Що читає |
|---|---|---|
| `PATCH /tenant {mode}` | Лише власник, з «Налаштування» → «Режим роботи»: `If-Match` — `version` щойно прочитаного `GET /tenant` (412 — ще раз прочитати й надіслати); після успіху перечитується `GET /me`, і `TenantUi` (елементи студії, «Майстри») змінюється одразу | Профіль з новим `mode`; «соло», поки активних майстрів більше одного, — 422 `errors.mode` (текст сервера) |
| `GET /staff` | — (кожне відкриття «Майстрів» і форма майстра — окремого `GET /staff/{id}` немає) | `[{id, display_name, bio, color, position, is_bookable, is_active, has_account, version}]` за `position`, власнику — і неактивні |
| `PATCH /staff/{id}` | `If-Match`; лише змінені `display_name`, `bio`, `color` (`#rrggbb`, явний `null` — без кольору чи опису), `is_bookable`, `is_active`; «Вище» / «Нижче» — `position` 0, 1, 2… лише тим, у кого він змінився | Майстра після зміни; 412 — перечитати, введене лишається; 422 `errors.is_active` (себе чи останнього активного) — під перемикачем; після успіху перечитується `GET /me` (чипи майстрів «Сьогодні») |

### Сітка слотів дня (1.4.13)

Серверну частину задачі 1.4.13 зроблено 2026-12-07 (арх. 7.24, `nails-server/openapi/openapi.json` — операція `v1.calendar.slots`), Android-частину — того ж дня (арх. 10.23): `MasterNetworkDataSource.calendarSlots()`, DTO `CalendarSlotsDto`, модель `CalendarSlots` (`:core:model`), фікстури `calendar_slots_*_200.json` і `problem_422_slots_period.json`, записані з локального стека сервера, у `ServerContractV0Test`. Сітку дня застосунок будує з двох запитів: `GET /calendar` (записи — блоки, робочий час, перерви, запис поза графіком; кешується, як і зараз) і `GET /calendar/slots` (вільні слоти зі станом; живий, онлайн). Поля `/availability` для сітки не змінювались.

| Запит | Що надсилає застосунок | Що читає |
|---|---|---|
| `GET /calendar/slots?from&to[&staff][&service[&addons[]]]` | `from`/`to` — включні дати тенанта, **до 7 днів** (більше — 422 `errors.to`); `staff` — як у календарі (власник без нього отримує всіх активних майстрів у порядку `position`, майстер студії — лише себе; чужий майстер — 403); `service` (+ `addons[]`) — лише якщо майстер сам обрав послугу для сітки (інакше в кожного майстра своя еталонна). Невідповідна послуга — 422 `errors.service`, додаткова — `errors.addons`; `addons` без `service` — 422 `errors.service` | Див. нижче |

```json
{"data": {
  "from": "2026-12-08", "to": "2026-12-08", "timezone": "Europe/Kyiv", "calendar_version": 0,
  "as_of": "2026-12-08T09:21:00+02:00", "service_id": null, "addon_ids": [],
  "staff": [
    {"staff_id": "…", "online_booking": "enabled",
     "service": {"id": "…", "name": "Манікюр гігієнічний", "duration_min": 60},
     "days": [{"date": "2026-12-08", "slot_step_min": 60, "slots": [
       {"start": "2026-12-08T09:00:00+02:00", "end": "2026-12-08T10:00:00+02:00", "offered": false, "not_offered_reason": "past"},
       {"start": "2026-12-08T11:45:00+02:00", "end": "2026-12-08T12:45:00+02:00", "offered": true, "not_offered_reason": null},
       {"start": "2026-12-08T14:00:00+02:00", "end": "2026-12-08T15:00:00+02:00", "offered": true, "not_offered_reason": null},
       {"start": "2026-12-08T16:00:00+02:00", "end": "2026-12-08T17:00:00+02:00", "offered": true, "not_offered_reason": null},
       {"start": "2026-12-08T17:00:00+02:00", "end": "2026-12-08T18:00:00+02:00", "offered": false, "not_offered_reason": "compaction"}]}]},
    {"staff_id": "…", "online_booking": "staff_disabled",
     "service": {"id": "…", "name": "Манікюр гігієнічний", "duration_min": 60},
     "days": [{"date": "2026-12-08", "slot_step_min": 60, "slots": [
       {"start": "2026-12-08T10:00:00+02:00", "end": "2026-12-08T11:00:00+02:00", "offered": false, "not_offered_reason": "online_booking_off"}]}]}
  ]
}}
```

(Приклад: о 09:21 у власниці записи 10:00–11:30 з буфером 15 хв і 15:00–16:00, перерва 13–14, ущільнення N = 3, мінімальний час 2 год; у майстрині онлайн-запис вимкнено, а графік 10–14 — далі так само 11:00, 12:00, 13:00.)

- **`as_of`** — момент, на який сервер порахував «минуле» й мінімальний час (`now`, округлене вгору до хвилини). Слот, що почався пізніше, застосунок може сам показати минулим, не чекаючи перечитування.
- **`calendar_version`** — та сама, що в `GET /calendar`: якщо відрізняється від кешованого календаря, один із двох запитів застарів — перечитати обидва. `calendar.changed` (realtime) теж перечитує обидва.
- **`staff[]`** — кожен майстер, якого бачить користувач (як у календарі). Ключ злиття з календарем — `(date, staff_id)`.
- **`staff[].service`** — еталонна послуга, для якої пораховано слоти (тривалість — як у цього майстра, з додатковими). Без `service` у запиті — найкоротша з онлайн-записом, яку майстер виконує; немає жодної з онлайн-записом — найкоротша з решти (тоді `online_booking = service_not_online`). `null` — рахувати нема для чого (не виконує обраної послуги чи жодної активної): слотів немає, `slot_step_min: null`. Застосунок показує, для якої послуги пораховано: «Відкриті для клієнтів — для послуги „Манікюр гігієнічний“, 60 хв» і дає обрати іншу (параметр `service`): на довшу послугу клієнт може бачити менше часу.
- **`staff[].online_booking`**: `enabled`; `booking_page_unavailable` — сторінка запису тенанта недоступна (немає правил запису чи тексту згоди); `staff_disabled` — у майстра вимкнено онлайн-запис; `service_not_online` — на цю послугу не записатися онлайн (чи майстер її не виконує). Невідоме значення — як не `enabled`.
- **`days[]`** — кожна дата періоду (вихідний — порожні `slots`). `slot_step_min` — крок сітки дати: `slot_step_minutes` правил або тривалість послуги з буферами («впритул»).
- **`slots[]`** — вільні слоти за зростанням `start`: моменти, з яких вміщується еталонна послуга, **так само, як вікна сторінки запису**. Тому після запису сітка починається від його кінця з буфером (запис 10:00–11:30 з буфером 15 хв — наступний слот 11:45, а не 12:00), вікна `[start, end)` **можуть перекриватися** (крок менший за тривалість або «впритул до наступного запису»), а вільний проміжок, куди послуга не вміщується (12:45–13:00 у прикладі), слотів не має. Показувати слот як момент початку; дотик — новий запис із цим `start` (майстер може записати в будь-який вільний час незалежно від `offered`).
- **`offered`** — сторінка запису пропонує цей час саме зараз; відкриті слоти — рівно вікна публічного `availability/slots` для того самого майстра й послуги (сервер перевіряє це тестом). У підсумку дня — «відкрито для клієнтів: N» = кількість `offered`.
- **`not_offered_reason`** (лише одна, перша за пріоритетом; `null`, коли `offered`): `past` — початок минув; `online_booking_off` — онлайн-запис вимкнено (див. `online_booking`); `beyond_horizon` — за горизонтом запису; `min_lead` — менше мінімального часу до запису; `compaction` — притримано ущільненням (клієнт бачить лише N вікон, найближчих до записів). Невідоме значення — нейтральне «ще не відкритий».
- Офлайн: `GET /calendar/slots` недоступний — сітка з кешу календаря без стану «відкритий». Екран дня завжди питає сервер, а відповіді для еталонних послуг (запит без `service`) застосунок зберігає на пристрої по датах (`CalendarSlotsStore`, DataStore `calendar_slots.json`: лише вільні слоти, `offered` і причина, без імен) — з них смуга дня у віджеті показує стани, поки відповідь свіжа й тієї самої `calendar_version`, що кешований день (арх. 10.23). Стирає їх `AccountDataCleaner` разом з іншими даними акаунта.
- **Що робить застосунок** (1.4.13, арх. 10.23): запитує один показаний день (`from` = `to`) разом із кожним перечитуванням календаря цього дня в сітці; без `staff` (фільтр чипами — на клієнті, як у календарі); `service` — лише коли майстер обрав «Інша послуга» (422 `errors.service`/`errors.addons` — назад до типової); `addons[]` не надсилає. Різні `calendar_version` у кеші дня й у відповіді — перечитує старіше (раз на пару версій); слоти показаного дня старші за 10 хв (`as_of`) — перечитує; слот, що почався до «зараз», показує минулим сам. Невідомі `online_booking` і `not_offered_reason` — нейтрально («онлайн-запис зараз недоступний», «ще ні»); `service: null` — місця без стану й рядок «Немає послуги, для якої рахувати вікна».

### Помічник: команди (1.6.1)

Сервер — арх. 8.14, 8.15 (`nails-server/openapi/openapi.json`, група `Agent`), Android — арх. 10.25: `AgentNetworkDataSource` (`:core:network`), фікстури `agent_turn_*`, `agent_plan_200.json`, `problem_402_credits_exhausted.json`, `problem_429_ai_daily_limit.json`, `problem_422_agent_*.json`, записані з локального стека сервера на заглушці AI, у `AgentNetworkDataSourceTest`; проти справжнього сервера — `AgentLiveServerCheckTest`.

| Запит | Що надсилає застосунок | Що читає |
|---|---|---|
| `POST /agent/turns` (голос) | Multipart: `client_turn_id` (UUIDv7, новий на команду, той самий — на кожен повтор після обриву), `input=voice_server`, `audio_duration_ms`, `context[screen]`, `context[date]`, `context[appointment_id]`, `context[client_id]`, `context[staff_id]` (лише ті, що дав екран), `client_now` (ISO з поясом), файл `audio` (`command.m4a`, `audio/mp4`: AAC, 16 кГц, моно, ~32 кбіт/с, ≤ 60 с) | 202 `{data: хід}`: `id`, `client_turn_id`, `status=queued`, `input`, `transcript: null`… Той самий `client_turn_id` ще раз — той самий хід (202) |
| `POST /agent/turns` (текст) | JSON: `client_turn_id`, `input=text` (поле помічника, приклади) або `voice_device` (1.6.5), `text` (≤ 2000), `context {screen, date?, appointment_id?, client_id?, staff_id?}`, `client_now`, `corrects_turn_id?` (1.6.4) | Те саме; `transcript` — уже сам текст |
| Відмови `POST /agent/turns` | — | 402 `credits_exhausted` і 429 `ai_daily_limit` — `detail` сервера майстру (ручний інтерфейс працює далі); 429 `too_many_requests` (20 команд за хвилину) — «Забагато команд за хвилину»; 422 `errors.audio` (порожнє, понад 2 МБ чи 60 с, формат) — текст сервера; 422 `errors.context.*` (запис, клієнт чи майстер, якого майстер не бачить) — «Відкритий запис чи клієнт уже недоступний». Обрив і 5xx — до 3 повторів з тим самим `client_turn_id` (паузи 1, 2, 4 с), далі «Повторити» (голос — поки запис на телефоні, 10 хв); 4xx не повторюються |

`context.screen`: `today` (день «Сьогодні» на сьогодні: без `date`, тож сервер сам бере сьогодні, якщо час ще не минув, інакше найближчий робочий день), `day` з `date` (будь-який інший показаний день — типова дата команди без дати, арх. 8.5.5), `week` з `date` (понеділок показаного тижня), `appointment` з `appointment_id`, `client` з `client_id`; `staff_id` — майстер, обраний чипом власника студії. Інші екрани контексту не дають.

### Помічник: перебіг ходу (1.6.2)

Події — у топіку користувача того самого потоку Mercure, що й `calendar.changed` (див. «Realtime»); `AgentEventParser` (`:core:network`), сирий потік локального сервера на заглушці AI — фікстура `agent_events.txt` (`AgentEventParserTest`), проти справжнього хаба — `AgentLiveServerCheckTest.theTurnsEventsComeThroughTheHub`.

| Подія (`event:`) | `data:` | Що робить застосунок |
|---|---|---|
| `turn.accepted` | `{turn_id, status}` (`transcribing` для голосу, `running` для тексту) | Стан ходу |
| `turn.transcript` | `{turn_id, text, low_confidence_spans, stt_model, fallback_used}` | Розпізнаний текст замість «Голосова команда · 0:07» (`low_confidence_spans` — для 1.6.4) |
| `turn.status` | `{turn_id, text}` | Рядок біля індикатора («Шукаю клієнток «Лена»…»), поки хід триває |
| `turn.answer` | `{turn_id, card}` | Картка відповіді (`card_schema: 1`) |
| `turn.plan` | `{turn_id, plan_id, version, card}` | Картка плану (замість `turn.answer`) |
| `turn.clarification` | `{turn_id, question, options[]}` | Питання й варіанти-чипи: дотик — нова команда з цим текстом |
| `turn.message` | `{turn_id, text}` | Коротка відповідь над карткою |
| `turn.completed` / `turn.failed` | `{turn_id, status}` / `{turn_id, code, message}` | Кінець ходу; `message` невдачі — майстру як є |
| `plan.updated` / `plan.executed` | `{plan_id, card}` | Нова картка плану (правка, відхилення, підтвердження чи відкат на будь-якому пристрої); стара версія не перекриває новішу |

Подія ходу, якого розмова не знає, чекає хвилину (воркер буває швидшим за відповідь 202 на телефон) і далі відкидається. Невідомий тип `turn.*`/`plan.*` ігнорується.

| Запит | Коли | Що читає |
|---|---|---|
| `GET /agent/turns/{id}` | Незавершений хід, про який потік мовчить 3 с (далі кожні 3 с, доки хід не скінчиться, щонайбільше ~10 хв); кожен незавершений хід — після повернення на передній план, мережі чи потоку; розмова після перезапуску | Хід як у 202: `status`, `transcript`, `message`, `answer`, `plan_id`, `clarification`, `error {code, message}`; завершеного ходу відповідь не повертає назад у «триває». 404 — хід недоступний (рахується як невдалий) |
| `GET /agent/plans/{plan_id}` | Хід дав `plan_id`, а картки ще немає (`turn.plan` загубився) | `{id, status, version, card}` |
| `POST /agent/turns/{id}/cancel` | «Скасувати» біля ходу, що триває | Хід `cancelled` (чи вже завершений — тоді як є) |

FCM `agent.plan_ready` — після push (1.4.6): у фоні потоку немає, а результат застосунок дочитує, щойно повертається на передній план.

