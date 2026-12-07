# Спайк 1.1.S1 — Mercure у FrankenPHP і realtime

**Дата:** 2026-12-07. **Задача плану:** 1.1.S1 (`docs/implementation-plan.md`), разом із 1.2.11. **Розділи архітектури:** 2.1, 5.6, 5.7 п. 8, 7.3, 7.7, 14.2, 19.

## Висновок

**Обрано вбудований у FrankenPHP хаб Mercure. Запасний варіант (SSE поверх Redis Streams в Octane, long-poll) не потрібен.**

Головна несподіванка: FrankenPHP 1.14.1 містить **Mercure 1.1.7**, а не 0.x, на яку розраховувала архітектура. Протокол 1.x змінився:
- токени — OAuth 2.0 JWT access token (RFC 9068) з правами в `authorization_details` (RFC 9396), а не claim `mercure.subscribe`/`mercure.publish`;
- підписка — параметри `match=` (точний топік) і `match_urlpattern=` (URL Pattern), а не `topic=`;
- директиви хаба — блок `issuer <iss> { publisher { jwt … } subscriber { jwt … } }` замість `publisher_jwt`/`subscriber_jwt`.

Усе це перевірено на локальному стеку (dev-compose, Octane + FrankenPHP, Horizon). **Не перевірено:** з'єднання через Cloudflare Tunnel — staging ще немає; перевірку перенесено в задачу 1.1.10 (нижче — що саме перевірити).

## Версії (з `frankenphp build-info` в образі `nails-server-dev:local`)

| Компонент | Версія |
|---|---|
| FrankenPHP | v1.14.1, PHP 8.5.13, Caddy v2.11.9 |
| `github.com/dunglas/mercure` і `…/mercure/caddy` | v1.1.7 |
| `github.com/golang-jwt/jwt/v5` | v5.4.0 |
| `web-token/jwt-library` (PHP, підпис JWT) | 4.3.1 (тягне `spomky-labs/pki-framework` 1.6.4, `web-token/jwt-rsa15` і `web-token/jwt-unsecured` 4.3.1) |
| OkHttp (клієнт SSE для перевірки) | `okhttp-jvm` і `okhttp-sse` 5.5.1 з Maven Central, як у застосунку |

Документацію хаба взято з вихідного коду модуля v1.1.7 (`proxy.golang.org/github.com/dunglas/mercure/@v/v1.1.7.zip`, каталог `docs/`).

## Що з'ясовано

### Формат JWT (підписник і видавець)

```jsonc
// Заголовок
{ "alg": "HS256", "typ": "at+jwt" }
// Claims токена підписника (POST /api/v1/realtime/token)
{
  "iss": "https://example.ua",                       // = ідентифікатор блоку issuer хаба (MERCURE_ISSUER, типово APP_URL)
  "sub": "<user_id>",
  "client_id": "https://example.ua",
  "aud": "https://api.example.ua/.well-known/mercure", // = resource_identifier хаба (MERCURE_AUDIENCE, типово MERCURE_PUBLIC_URL)
  "iat": 1796637600, "exp": 1796641200,              // 1 год
  "jti": "urn:uuid:…",
  "authorization_details": [{
    "type": "https://mercure.rocks/authorization-detail",
    "actions": ["subscribe"],
    "topics": [
      { "match": "https://example.ua/rt/t/<tenant>/u/<user>", "match_type": "exact" },
      { "match": "https://example.ua/rt/t/<tenant>/s/:staff", "match_type": "urlpattern" } // власник; майстру — exact свого staff
    ]
  }]
}
```

Токен видавця — той самий формат з `"actions": ["publish"]`, `"topics": [{"match": "*"}]`, строк 5 хв, новий на кожну публікацію. Підпис — HS256, **окремі ключі** видавця й підписника (`MERCURE_PUBLISHER_JWT_KEY`, `MERCURE_SUBSCRIBER_JWT_KEY`, ≥ 32 байти; `web-token/jwt-library` і сам хаб на коротший ключ відмовляють/попереджають).

Перевірки хаба (запити до dev-хаба, `GET /.well-known/mercure?match=…`):

| Токен | Відповідь |
|---|---|
| Правильний | 200 `text/event-stream` |
| Без токена (анонімні підписки вимкнено) | 401, `WWW-Authenticate: Bearer resource_metadata=…` |
| Підписаний іншим ключем | 401 `invalid_token` |
| Прострочений | 401 `invalid_token` |
| Чужий `aud` / чужий `iss` | 401 `invalid_token` |
| `typ: JWT` замість `at+jwt` | 401 `invalid_token` |
| `alg: none` | 401 `invalid_token` |
| Не JWT («bogus») | 400 |
| Токен підписника для публікації / видавця для підписки | 401 `invalid_token` (кожен перевіряється лише своїм ключем) |
| Стара схема 0.x (`"mercure": {"subscribe": ["*"]}` без `authorization_details`) | 200, але **жодних прав**: приватні оновлення не приходять (перевірено) |

### Підписка: Bearer (Android) і cookie (веб)

- `Authorization: Bearer <jwt>` — працює з curl і з **OkHttp 5.5.1 SSE** (`EventSources.createFactory(client)`, `okhttp-jvm` + `okhttp-sse` 5.5.1, okio 3.17.0, kotlin-stdlib 2.5.0 — ті самі версії, що в застосунку): `onOpen 200 text/event-stream`, події з `type`/`id`/`data`.
- Cookie: хаб читає токен з cookie `cookie_name` (типово `__Secure-mercure_access_token`; у dev по HTTP — `mercure_access_token`, `MERCURE_COOKIE_NAME`). Перевірено тим самим токеном у `Cookie:` — ті самі події, що й з Bearer. Видачу cookie веб-адмінці (`app.example.ua`, той самий origin, без CORS) робить етап 3.
- Токена в query-параметрі хаб 1.x не приймає (лише в режимі сумісності) — він і не потрібен.
- Хаб реєструє підписника до відправки заголовків відповіді й одразу шле коментар `:`: після `200` підписка вже діє.
- Відповідь: `Content-Type: text/event-stream`, `Cache-Control: private, no-cache, no-store, must-revalidate, max-age=0`, `X-Accel-Buffering: no`, `Incremental: ?1`. Стиснення потоку в `deploy/Caddyfile` вимкнено (`@compressible not path /.well-known/mercure`): з `Accept-Encoding: gzip` відповідь без `Content-Encoding`.

### Публікація з Horizon через HTTP

`POST http://app:8080/.well-known/mercure` (`application/x-www-form-urlencoded`: `topic` — повторюваний, перший канонічний, решта альтернативні; `type`, `data`, `private=on`) з `Authorization: Bearer <токен видавця>` → 200 і id події. Перевірено з контейнера `horizon` (чистий PHP CLI, поза FrankenPHP): подія дійшла до підписників. Пакет `symfony/mercure` не потрібен.

`mercure_publish()` FrankenPHP із запитів Octane не використовуємо й не перевіряли: усі публікації — після коміту, задачею черги (`notifications`) через HTTP. Так один шлях для всіх процесів, з повторами задачі, а відповідь API не чекає хаба.

### Heartbeat

Директива `heartbeat 25s` (типово 40 с): коментар `:` через 25 с після останнього запису в потік (таймер скидається будь-яким записом). За 10+ хв спостереження проміжок між записами в потоці не перевищував 25,0 с.

### Тривалість з'єднання (≥ 10 хв)

- **Типовий `write_timeout` хаба — 600 с:** хаб сам закриває кожне з'єднання через 80–100 % цього строку, тобто кожні 8–10 хв. Тому `write_timeout 0s`: з'єднання живе, доки клієнт не відключиться або не настане `exp` токена (хаб закриває через 80–100 % **залишку** строку токена, тож перед перепідключенням застосунок має брати новий токен, а не перевикористовувати старий).
- Локально (без тунелю): 6 підписників curl трималися **14 хв** (до ручної зупинки), OkHttp з `readTimeout` 40 с — **11,5 хв** (межа, задана самій перевірці), без жодного обриву; heartbeat приходив кожні 25 с.
- На зупинці `app` з `write_timeout 0s` хаб закриває потоки одразу — клієнти перепідключаються (арх. 14.3).

### Приватні топіки та ізоляція

Топіки: `{PUBLIC_BASE_URL}/rt/t/{tenant}/u/{user}` і `…/rt/t/{tenant}/s/{staff}`; усі оновлення — `private=on`. Матриця на dev-стенді (студія `studio-check-129`: власниця й майстриня, тенант `demo`; події — справжні зміни через API і Horizon):

| Підписник | Матчери підписки | Отримав |
|---|---|---|
| Власниця студії (Bearer) | свої з API (`u/власниці`, `s/:staff`) | записи обох майстрів, свій розклад, свою подію `u/…` |
| Та сама власниця, токен у cookie | ті самі | те саме |
| Майстриня студії | свої з API (`u/своя`, `s/свій`) | лише свої записи й розклад |
| Майстриня з матчерами власниці | `u/власниці`, `s/:staff` | **лише свої** записи: матчер лише вибирає, право дає токен |
| Власниця `demo` | свої | лише події `demo` |
| Власниця `demo` з матчерами студії | `u/…`, `s/:staff` студії | **нічого** |

Той самий набір перевірок автоматизовано: `tests/Feature/Realtime/MercureIsolationTest.php` (справжній хаб FrankenPHP у тесті), разом із контрольним тестом, що публічне (не `private`) оновлення дійшло б і до чужої підписки — тобто ізоляцію забезпечує саме токен.

### Конфігурація хаба

Директиви (`App\Platform\Realtime\MercureHub::directives()`, Octane вставляє їх у `{$CADDY_SERVER_EXTRA_DIRECTIVES}` маршруту PHP):

```caddyfile
mercure {
	name nails
	issuer https://example.ua {
		publisher {
			jwt {env.MERCURE_PUBLISHER_JWT_KEY} HS256
		}
		subscriber {
			jwt {env.MERCURE_SUBSCRIBER_JWT_KEY} HS256
		}
	}
	resource_identifier https://api.example.ua/.well-known/mercure
	transport local
	heartbeat 25s
	write_timeout 0s
}
```

- **`name` обов'язковий:** `deploy/Caddyfile` імпортує маршрут PHP двічі (хост адмінки й решта хостів), тож хабів два, а безіменний дозволено лише один — без `name` застосунок не стартує (`only one unnamed Mercure hub is allowed per configuration`). Хаби з однаковою назвою ділять транспорт: публікація через `app:8080` дійшла до підписника на хості адмінки (перевірено).
- **`resource_identifier` закріплено:** інакше хаб виводить `aud` з адреси кожного запиту, і токен для `https://api.example.ua/…` не годився б для публікації через `http://app:8080/…`.
- **`transport local`** — без історії (`Last-Event-ID` нічого не дочитує): SSE не є джерелом істини, після перепідключення застосунок перечитує екран через REST (арх. 7.7). Не потрібні ні файл BoltDB, ні том, ні права на `/data` у прод-образі.
- **Ключі в Caddyfile не потрапляють:** лише плейсхолдери `{env.…}`, значення хаб бере з оточення контейнера `app`.
- Без обох ключів хаб вимкнено (`octane.mercure = null`): `/.well-known/mercure` іде в Laravel (404). Так працюють CI-джоби й тести.
- У dev хаб попереджає, що `resource_identifier` не `https` (RFC 9728) — на сервері адреса `https`.

### Затримка «зміна → подія»

Від відповіді API до події в потоці: **0,1–0,4 с** (6 вимірів, разом з API 0,2–0,7 с). Головна складова — сон порожньої черги Horizon: типово 3 с (перші виміри давали до 2,8 с), тому в supervisor `fast` поставлено `sleep: 1`.

## Не перевірено й чому

- **З'єднання через Cloudflare Tunnel ≥ 10 хв** — немає staging і тунелю (1.1.10, Z1–Z3). Перевірити там: (1) `curl -N` і клієнт застосунку на `https://<staging>/.well-known/mercure` тримаються ≥ 10 хв, heartbeat 25 с не дає Cloudflare закрити «тихе» з'єднання (100 с); (2) Cloudflare не буферизує `text/event-stream` (подія приходить за ≤ 1 с); (3) `aud`: `MERCURE_PUBLIC_URL` = публічна адреса хаба staging; (4) `CADDY_TRUSTED_PROXIES` — CIDR мережі `backend`.
- **`mercure_publish()` з Octane** — не використовуємо.
- **`response()->eventStream()` під Octane** (запасний варіант) — не знадобився.

## Як відтворити

```sh
# dev-стек із хабом (ключі для dev — deploy/env/dev.env)
cd deploy && docker compose -f compose.yaml -f compose.dev.yaml up -d app horizon
docker compose -f compose.yaml -f compose.dev.yaml run --rm ops auth:login-code +380501234567
# токен майстра → токен підписника
curl -s -H 'Accept: application/json' -H 'Content-Type: application/json' \
  -d '{"phone":"0501234567","code":"<код>","device_id":"dev-1","device_name":"curl"}' http://localhost:8080/api/v1/auth/token
curl -s -X POST -H 'Accept: application/json' -H 'Authorization: Bearer <token>' http://localhost:8080/api/v1/realtime/token
# підписка (SSE): subscribe_url і token з відповіді
curl -N -H 'Authorization: Bearer <jwt>' '<subscribe_url>'
# у другому терміналі — будь-яка зміна запису чи розкладу через API → event: calendar.changed

# автоматичні перевірки
docker compose -f compose.yaml -f compose.dev.yaml exec app vendor/bin/pest tests/Feature/Realtime tests/Unit/Realtime
```
