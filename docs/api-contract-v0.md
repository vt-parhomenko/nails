# Контракт API майстра v0, на який розраховує Android

**Стан на 2026-12-06.** Серверна задача 1.1.8 ще в роботі, тому застосунок написано за архітектурою (розділи 7.1, 7.3, 7.4, 7.11). Архітектура не фіксує форму JSON-відповідей, тому нижче — припущення Android. Якщо сервер зробить інакше, правити треба `core/network/src/main/kotlin/ua/nails/core/network/model/Dtos.kt` і тести `MasterNetworkDataSourceTest`.

## Загальне

- **Базовий URL** — параметр збірки (`nails.apiBaseUrl.*` у `gradle.properties`), шляхи відносні: `api/v1/...`.
- **Заголовки кожного запиту:**
  - `Accept: application/json`;
  - `X-App-Version: <versionCode>` — ціле число (`1`, `2`, …), яке зростає з кожною збіркою. Сервер порівнює його з мінімальною версією і відповідає `426` з `code: app_update_required`;
  - `Authorization: Bearer <token>` — для всіх запитів, коли майстер увійшов.
- **Обгортка `data`.** Один ресурс приймається і як `{...}`, і як `{"data": {...}}` (типова обгортка Laravel `JsonResource`). Список — завжди `{"data": [...], "meta": {"next_cursor": "..." | null}}`.
- **Невідомі поля ігноруються,** невідомий `status` запису показується нейтрально. Ідентифікатори — рядки (числа теж приймаються).
- **Час:** моменти ISO 8601 зі зсувом (`2026-12-07T12:00:00+02:00` або `Z`); дати `YYYY-MM-DD`.
- **Гроші:** ціле число копійок + `currency` (якщо `currency` немає — `UAH`).

## Помилки (`application/problem+json`)

```json
{"type": "about:blank", "title": "…", "status": 422, "detail": "…", "code": "validation_failed",
 "errors": {"code": ["…"], "phone": ["…"]}}
```

| HTTP | Що робить застосунок |
|---|---|
| `401` | Якщо запит ішов із токеном — забуває сесію й повертає на «Вхід». На `POST /auth/token` — «Неправильний номер або код» |
| `422` | На вході: «Неправильний номер або код»; поле з `errors.phone` / `errors.code` підсвічується |
| `426` або `code: app_update_required` | «Ця версія застосунку застаріла» |
| `429` | «Забагато спроб» (заголовок `Retry-After` читається) |
| `5xx`, тіло не JSON (наприклад, сторінка Cloudflare) | «Сервер тимчасово недоступний» |

## Ендпоінти

### `POST /api/v1/auth/token`

Запит:
```json
{"phone": "+380671234567", "code": "123456", "device_id": "<uuid на встановлення>", "device_name": "Google Pixel 8"}
```
`tenant_id` не надсилається (вибір тенанта при кількох членствах — задача 1.4.8). Код — 6 цифр (SMS або `auth:login-code`).

Відповідь `200`/`201`:
```json
{"token": "1|plain-text-token", "expires_at": "2027-03-06T12:00:00+02:00"}
```
`expires_at` необов'язкове.

### `POST /api/v1/auth/logout`

Bearer. Відповідь `204` (тіло ігнорується). Помилка мережі не заважає виходу: локально токен видаляється завжди.

### `GET /api/v1/me`

```json
{
  "user": {"id": "…", "name": "Олена", "phone": "+380671234567"},
  "tenant": {"id": "…", "name": "Студія Олени", "slug": "olena", "mode": "solo", "timezone": "Europe/Kyiv"},
  "role": "owner",
  "staff": [{"id": "…", "display_name": "Олена"}]
}
```
`mode`: `solo` | `studio`; `role`: `owner` | `master`. Часовий пояс тенанта визначає, що таке «сьогодні» і в якому поясі показувати час. Без `timezone` — `Europe/Kyiv`.

### `GET /api/v1/appointments?from=YYYY-MM-DD&to=YYYY-MM-DD[&cursor=…]`

`from` і `to` — включні дати в поясі тенанта (для екрана «Сьогодні» `from = to`). Застосунок іде за `meta.next_cursor`, доки він не стане `null` (не більше 20 сторінок).

```json
{
  "data": [{
    "id": "…",
    "status": "confirmed",
    "starts_at": "2026-12-07T10:00:00+02:00",
    "ends_at": "2026-12-07T11:30:00+02:00",
    "client": {"id": "…", "display_name": "Олена", "phone": "+380671234567"},
    "client_name_snapshot": "Олена",
    "items": [{"name": "Манікюр з покриттям", "kind": "main", "duration_min": 90, "price_amount": 65000}],
    "total_price_amount": 65000,
    "currency": "UAH",
    "client_comment": null,
    "staff_note": null
  }],
  "meta": {"next_cursor": null}
}
```
Обов'язкові лише `id`, `starts_at`, `ends_at`. `status`: `pending` | `confirmed` | `completed` | `cancelled` | `declined` | `no_show`. Ім'я клієнта береться з `client.display_name`, інакше з `client_name_snapshot`.
