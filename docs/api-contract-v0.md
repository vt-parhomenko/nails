# Контракт API майстра v0 з боку Android

**Стан на 2026-12-07.** Серверні задачі 1.1.8 (API майстра v0), 1.2.7 (HTTP-платформа) і 1.2.12 (профіль тенанта) завершено. Повний контракт задає сервер:
- `nails-server/openapi/openapi.json` (генерує Scramble, CI-джоб `openapi`);
- архітектура, розділи 7.12 (API v0), 7.14 (HTTP-платформа), 7.15 (профіль і «Поділитись»).

Тут описано лише те, що з цього контракту читає застосунок і як він реагує. Перший варіант документа писався до сервера, за припущеннями. Відповіді нижче звірено з dev-сервером 2026-12-06 і з кодом і тестами сервера після 1.2.7 (2026-12-07): форма `POST /auth/token`, `GET /me` і `GET /appointments` не змінилась.

Відповіді сервера лежать у фікстурах `core/network/src/test/resources/server-v0/` (звідки кожна — README там же). `ServerContractV0Test` проганяє їх крізь увесь мережевий шар. Якщо сервер зміниться, треба оновити фікстури й правити `core/network/src/main/kotlin/ua/nails/core/network/model/Dtos.kt` разом із тестами `MasterNetworkDataSourceTest` і `ServerContractV0Test`.

**Розбіжність в `openapi.json` сервера (2026-12-07):** схема `AppointmentResource.items` описана як масив рядків, а сервер віддає масив об'єктів `{service_id, name, kind, duration_min, price_amount}` (`AppointmentResource::toArray()`, фікстури `appointments_page*_200.json`). Застосунок читає об'єкти; схему треба виправити на сервері (Scramble не вивів тип замикання `map`).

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
| `412` `version_mismatch` (PATCH із застарілим `If-Match`, 1.2.7) | «Дані вже змінилися. Оновіть екран і спробуйте ще раз»; екран перечитує ресурс |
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

### `GET /api/v1/appointments?from=YYYY-MM-DD&to=YYYY-MM-DD[&cursor=…]`

Онлайн-список (`AppointmentsRepository`) для екрана «Записи» (1.4.2); «Сьогодні» з 1.4.1 читає календар. `from` і `to` — включні дати в поясі тенанта; у список потрапляють записи, що **починаються** в період. Застосунок іде за `meta.next_cursor`, доки він не стане `null` (не більше 20 сторінок по `per_page` = 50 за замовчуванням). Фільтри `staff` і `status[]` застосунок поки не надсилає.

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
Застосунок вимагає лише `id`, `starts_at`, `ends_at`, а читає ще `status`, `client`, `client_name_snapshot`, `items[]` (`name`, `kind`, `duration_min`, `price_amount`), `total_price_amount`, `currency`, `client_comment`, `staff_note`. `status`: `pending` | `confirmed` | `completed` | `cancelled` | `declined` | `no_show`. Ім'я клієнта береться з `client.display_name`, інакше з `client_name_snapshot`.

### Чого застосунок ще не використовує

`GET/PATCH /api/v1/tenant` і `GET /api/v1/tenant/share` (1.2.12) — екрани «Профіль» (1.4.5) і «Поділитись» (1.4.10). Відповіді загорнуто в `{"data": …}` (арх. 7.15); PATCH — з `If-Match`, зміна профілю доступна лише власнику (майстру студії — 403 `forbidden`).
