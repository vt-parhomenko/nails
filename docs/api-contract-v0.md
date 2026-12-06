# Контракт API майстра v0 з боку Android

**Стан на 2026-12-06.** Серверну задачу 1.1.8 завершено. Повний контракт задає сервер:
- `nails-server/openapi/openapi.json` (генерує Scramble, CI-джоб `openapi`);
- архітектура, розділ 7.12 «API майстра v0: як реалізовано в задачі 1.1.8».

Тут описано лише те, що з цього контракту читає застосунок і як він реагує. Перший варіант документа писався до сервера, за припущеннями. Відповіді нижче звірено з dev-сервером 2026-12-06.

Фактичні відповіді dev-сервера записано у фікстури `core/network/src/test/resources/server-v0/` (токен замінено вигаданим того самого вигляду). `ServerContractV0Test` проганяє їх крізь увесь мережевий шар. Якщо сервер зміниться, треба перезаписати фікстури й правити `core/network/src/main/kotlin/ua/nails/core/network/model/Dtos.kt` разом із тестами `MasterNetworkDataSourceTest` і `ServerContractV0Test`.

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

Застосунок розрізняє помилки за HTTP-статусом і полем `code`, а не за текстом `title`.

| Відповідь | Що робить застосунок |
|---|---|
| `401` | Якщо запит ішов із токеном — забуває сесію й повертає на «Вхід» |
| `403` з `code: no_active_membership` на `POST /auth/token` | «У цього номера немає доступу до жодного кабінету…» (код правильний, але активного членства немає) |
| `403` без відомого `code` (наприклад, HTML-сторінка Cloudflare) | «Сервер тимчасово недоступний» |
| `422` (`login_code_invalid`, `validation_failed`) на вході | «Неправильний номер або код»; поле з `errors.phone` / `errors.code` підсвічується |
| `426` або `code: app_update_required` | «Ця версія застосунку застаріла» |
| `429` | «Забагато спроб» (заголовок `Retry-After` читається) |
| `5xx`, тіло не JSON | «Сервер тимчасово недоступний» |

Неправильний код, невідомий номер і вимкнений користувач дають ту саму відповідь `422 login_code_invalid`, тож вхід не розкриває зареєстровані номери.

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
`mode`: `solo` | `studio`; `role`: `owner` | `master`. `user.name` буває `null` (тенант із `tenant:create` без `--owner-name`). Застосунок поки не читає `staff_id` і `tenant.currency`. Часовий пояс тенанта визначає, що таке «сьогодні» і в якому поясі показувати час. Без `timezone` — `Europe/Kyiv`.

### `GET /api/v1/appointments?from=YYYY-MM-DD&to=YYYY-MM-DD[&cursor=…]`

`from` і `to` — включні дати в поясі тенанта (для екрана «Сьогодні» `from = to`); у список потрапляють записи, що **починаються** в період. Застосунок іде за `meta.next_cursor`, доки він не стане `null` (не більше 20 сторінок по `per_page` = 50 за замовчуванням). Фільтри `staff` і `status[]` застосунок поки не надсилає.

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

### Чого застосунок v0 ще не використовує

`GET /api/v1/calendar` (робочий час, перерви, записи за днями) — з'явиться разом з екраном розкладу (віха 1.4).
