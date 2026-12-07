# Нотатки для агентів і розробників

- Мова: коментарі, документація й тексти інтерфейсу — українською; код, ідентифікатори й повідомлення комітів — англійською.
- PHP, Composer і Node локально не встановлені й не потрібні: усі команди виконуються в контейнерах (див. README.md).
  Не встановлюй PHP на хост і не додавай laravel/boost.
- Перед змінами читай відповідні розділи архітектури (`../docs/architecture.md`) і задачу плану (`../docs/implementation-plan.md`).
- Версії лише точні: Composer і npm без діапазонів, образи за digest, дії CI за SHA.
- Тенантні дані — лише через `App\Platform\Tenancy\TenantDb` (або middleware `tenant.*` і `TenantJob`); рантайм працює під `nails_app`
  з RLS. Нова таблиця — макросами `tenantId()`/`tenantForeign()`/`tenantRls()` і має пройти `RlsCatalogTest` (арх. 5.4, 5.7).
- Тести ізоляції (арх. 5.7, задача 1.2.8) беруть таблиці з каталогу БД, а маршрути — з роутера: нова тенантна таблиця має отримати
  рядки в `Tests\Support\Isolation\TenantFixture` (інакше падає `TenantTablesIsolationTest`), новий маршрут — запит у
  `IsolationProbes` з id іншого тенанта, якщо маршрут їх приймає (інакше падає `ApiIsolationTest`). Ту саму матрицю шле E2E проти
  FrankenPHP з одним воркером (`tests/OctaneIsolation`, `deploy/compose.ci.yaml` profile `isolation`): відповідь не має повторювати
  чужий id навіть із запиту — невідомий id у фільтрі краще відхилити 422, ніж віддати назад.
- Глобальна таблиця (без RLS) — лише свідомо: додати в allowlist `tests/Support/Tenancy/RlsCatalog.php`; `tenant_id` у глобальній
  таблиці дозволено тільки `tenant_memberships` і `personal_access_tokens` (арх. 4.12).
- Модуль бере з іншого модуля лише `Contracts`, `Actions`, `Events` і їхні типи (`Data`, `Enums`, `Exceptions`) —
  `tests/Arch/ModulesTest.php`; там само: контракти — інтерфейси, Actions — `final` з `handle()` без HTTP-шару,
  доменні події — `final readonly` + `ShouldDispatchAfterCommit` без моделей, слухачі синхронні (роботу в черзі —
  окремою `TenantJob`/`#[SystemJob]`, арх. 3.2). Переліки значень — PHP-enum у `Modules/*/Enums`,
  і кожен звірено з CHECK-обмеженням колонки (`SliceSchemaTest`). Поліморфні зв'язки — лише через аліаси morph map.
- Токени — лише `User::createTenantToken()` (тенант і строк дії обов'язкові); jsonb-об'єкти — каст `JsonObject`, text[] — `PostgresTextArray`.
- Коди входу перевіряє лише `Identity\Support\LoginCodes::verify()`. Постійний код демо-майстра (`LOCAL_LOGIN_*`, лише
  `deploy/env/dev.env`) — `LocalLoginCode`, умова `APP_ENV=local` у коді (тест `LocalLoginCodeTest`); не послаблюйте її.
- Feature-тести не використовують `RefreshDatabase`/`DatabaseTransactions`: стан БД дає `Tests\Support\RefreshTestDatabase`.
- Фікстури схеми для тестів — `Tests\Support\Schema\Seed` (пише через `pgsql_migrator`, перевірки йдуть під `nails_app`).
- Команди оператора — лише в `app/Modules/Ops/Console/Commands`, наслідують `OperatorCommand` (журнал `ops_audit_log`); телефони
  в аргументах оголошуються в `$maskedPhoneInputs`. З'єднання `pgsql_ops` (BYPASSRLS) — лише через `Platform\Tenancy\OpsDb`
  і лише в класах з переліку `tests/Arch/OpsTest.php` (арх. 5.5). Тексти консолі — `resources/lang/uk/ops.php`.
- Дані іншого модуля — через його `Contracts` (реалізація реєструється в `<Модуль>ServiceProvider` як `scoped`), а не через моделі.
- У `$signature` команд не пишіть фігурних дужок в описах опцій: парсер Laravel сприйме `{x}` як ще один аргумент.
- API: маршрути — `routes/api.php`, HTTP-шар модуля — `Modules/<Модуль>/Http/{Controllers,Requests,Resources,Problems}`; ресурси обгортають
  типізовані DTO. Помилки — лише `problem+json`: очікувана помилка з власним кодом — підклас `Platform\Http\Problems\ApiProblem` з
  константами `STATUS` і `CODE` (новий код — і в каталог арх. 7.11, і заголовок у `resources/lang/uk/problems.php`;
  `ProblemCatalogTest` звіряє їх). PATCH API майстра — з `if.match` (версію бере `RequireIfMatch::version()`, порівнює Action
  під `FOR UPDATE` і кидає `Platform\Support\VersionConflict` → 412). Створення даних з арх. 7.8 — з `idempotent:{scope}`,
  ліміти — `throttle:<ім'я>` з `Platform\Http\RateLimits`; ці правила маршрутів перевіряє `RouteConventionsTest`.
- Після зміни маршрутів, запитів чи ресурсів API — `php artisan scramble:export` (на мігрованій БД) і коміт `openapi/openapi.json`:
  CI-джоб `openapi` падає на розбіжності. Справжні відповіді матриці `IsolationProbes` звіряє з контрактом `OpenApiConformanceTest`:
  хибно виведений Scramble тип виправляйте в ресурсі (`(int)` для лічильника з `$count = 0` — `@var int` Scramble ігнорує), новий ключ
  розширення problem — у `ProblemSchema::extensions()`, `ValidationException` з допоміжного методу — `@throws` у контролері. Класи Scramble (dev-залежність) у рантайм-коді — лише в `Platform\Http\OpenApi` і атрибутах
  `#[Group]`; у `config/scramble.php` — лише як рядки `::class`.
- Публічні API-маршрути — `no.store` (Cache-Control: no-store на будь-якій відповіді, найзовнішній) і `tenant.slug` (транзакція на весь запит, відповідь ≥ 400 відкочує все, зокрема ключ
  ідемпотентності); створення даних за запитом клієнта — з `idempotent:{scope}`. Advisory-lock запису, розкладу й правил — лише через
  `Platform\Tenancy\TenantLocks` (єдиний порядок ключів, арх. 6.5). Точка збереження всередині транзакції запиту —
  сирим `SAVEPOINT`, не вкладеним `transaction()`: на дедлоку Laravel не відкочує точку збереження в PostgreSQL.
- Тести з `Http::fake()`: заглушки додаються, а не замінюються — для іншої відповіді в тому самому тесті спершу
  `Http::swap(new Illuminate\Http\Client\Factory)`. Час БД (`now()` у SQL) не підкоряється `CarbonImmutable::setTestNow()`.
  Гонки — `Tests\Support\Concurrency\ParallelRequests` (окремі процеси PHP; лише закомічені дані, реальний час). Бар'єр чекайте
  за конкретним ключем advisory-lock у `pg_locks` (`(classid::bigint << 32) | objid` = `hashtextextended(ключ, 0)`), а не за кількістю
  очікувань: процеси попереднього збою можуть ще висіти. `pg_stat_activity` у відкритій транзакції тесту — знімок на її початок.
  Рядок `tenants` у тесті тримайте `FOR NO KEY UPDATE`: `FOR UPDATE` блокує перевірки FK (`FOR KEY SHARE`) у будь-якій вставці тенанта.
- Не логуйте ПД і секрети; `SecretRedactor` маскує телефони, токени й коди, але не імена. SQL у журнал іде лише з плейсхолдерами
  (`mask_bindings_in_exception_messages`, `QueryException` у `SecretRedactor`), PostgreSQL не пише значень параметрів.
  Журнал доступу Caddy пише URI разом із query: параметри з ПД чи секретами (`q`, `cursor`, `authorization`) замінює фільтр
  у `deploy/Caddyfile`; новий такий параметр (чи ПД у шляху) — туди ж і в `tests/Unit/Security/AccessLogTest.php`.
- Послуги змінюються лише через Actions модуля Catalog (журнал, `calendar_version++`, подія `ServicesChanged` → purge), не через
  модель `Service`. Ціна й тривалість послуги в конкретного майстра — `ServiceDirectory::forStaff()` (перевизначення `staff_services`,
  `null` — не виконує), а не `find()`; `staff_services` зберігає лише відмінності від типового (арх. 4.3, 7.16).
- Розклад змінюється лише через Actions модуля Scheduling (`SetWeeklyTemplate`, `Create|Update|DeleteScheduleException`): ексклюзивний
  `TenantLocks::scheduleExclusive()`, журнал, `calendar_version++`, подія `ScheduleChanged`; доменні правила інтервалів і дат —
  `Scheduling\Support\ScheduleValidation` (перевіряють самі Actions, тож однаково для API й агента). Робочий час майстра на дату —
  лише `Scheduling\Availability\EffectiveSchedule` (шаблон + винятки в порядку створення), а не таблиці розкладу напряму (арх. 7.17).
- Правила запису змінюються лише через Actions (`UpdateBookingRules`, `Create|Update|DeleteBookingRulesPeriod`) під
  `TenantLocks::rulesExclusive()`. Правила на дату — `Scheduling\Support\EffectiveRules` (дефолт + період, NULL у періоді —
  «успадкувати»), а не дефолтний рядок напряму; лише bootstrap сторінки запису бере дефолт (`BookingRules::clientWindow()`, арх. 7.18).
- Вільні вікна — лише рушій `Scheduling\Contracts\Availability` (з БД без кешу: повторна перевірка під lock, альтернативи) або
  `Scheduling\Availability\AvailabilityCache` (лише показ: сторінка запису, `GET /api/v1/availability`, `GET /api/v1/calendar/slots`); вибір послуг і майстра
  (основна чи комбо, додаткові, «будь-який») перевіряє `Scheduling\Contracts\BookingTargets` — однаково для вікон, запису й API
  майстра (арх. 6.8). Ключ кешу містить `calendar_version`: будь-яка зміна, що впливає на вікна, збільшує її у своїй транзакції.
  У тестах кеш теж увімкнено (сховище `array`): дані, вставлені через `Seed` після першого читання вікон у тому самому тесті, без
  `calendar_version++` не видно. У кеші — лише масиви скалярів (`cache.serializable_classes = false`).
- Сітка слотів дня (`GET /calendar/slots`, арх. 7.24) — лише `Scheduling\Availability\StaffCalendarSlots` поверх рушія (аудиторія
  `STAFF` через `AvailabilityCache`): власної логіки слотів у ній немає. Причину, чому вікно не `recommended`, і крок сітки
  рахує сам рушій (`StaffSlot::$notOfferedReason`, `DaySlots::$steps`) з тих самих фільтрів; онлайн-запис — `BookingTargets`
  з аудиторією `CLIENT`. Нова причина — випадок `NotOfferedReason` (порядок = пріоритет) і рядок у рушії; зміна формату
  `AvailabilityCache::encode()` — `AvailabilityCache::FORMAT++`. Рівність відкритих слотів із публічним `availability/slots`
  стереже `CalendarSlotsTest`.
- Записи змінюються лише через Actions модуля Booking (арх. 7.19): статус — через `Support\StatusTransition` (переходи —
  `AppointmentStatus::canBecome()`, із `cancelled` — лише `RestoreAppointment`), рядок — після `AppointmentRows::lock()` (lock-и
  майстер-дня в порядку `TenantLocks::forBooking()`, далі `FOR UPDATE`), журнали, `calendar_version++` і подія `AppointmentChanged` —
  `Support\AppointmentSideEffects`. Транзакція з кількома змінами записів (пакет планувальника, план агента) бере всі advisory-lock
  одразу, до першої зміни: `calendar_version++` блокує рядок `tenants` до коміту, і пізніший lock майстер-дня дав би дедлок зі
  звичайним записом. Дії із записом — `if.match:optional` (`RequireIfMatch::optionalVersion()`), PATCH — `if.match`.
- Права в студії (арх. 5.6, 7.21) — Policies модулів (`<Модуль>/Policies`, звичайні класи з методами на `Identity\Data\Member`)
  і скоупи `VisibleToActor` (записи — `Booking\Support`, клієнти — `Clients\Support`); `Member::canSeeStaff()` — лише їхня
  основа, контролери перевіряють Policies. Чужий запис чи клієнт — 404, чужий майстер у параметрах — 403. Майстра, названого
  вільно (агент, `master_ref`), — `Member::staffFor()`: майстер студії завжди діє за себе. Доступ дає лише активне членство
  з активним майстром у неприпиненому тенанті (`ActiveMembershipResolver`, `IssueStaffToken`); зміни складу майстрів
  (`is_active`, `is_bookable`, `position`, `tenant:staff:add`) збільшують `calendar_version`.
- Клієнти змінюються лише через Actions модуля Clients (арх. 7.20): журнал без ПД (лише які поля змінено, чи є причина),
  подія `ClientsChanged`. Читання для API — `Clients\Support\ClientViews` зі скоупом `VisibleToActor` (майстер студії бачить
  клієнтів зі своїми записами й створених ним); дані клієнтів для інших модулів — `ClientDirectory`. Нормалізація імен для
  пошуку — `NameNormalizer`, та сама, що в згенерованій `clients.search_name` і в `name_variants`. Лічильники візитів —
  похідні: їх перераховує `Booking\Support\ClientVisitStatsRefresher` у кожній зміні запису (`version` клієнта не росте).
  Дії, що зачіпають і записи, і клієнтів (склейка, стирання), блокують рядки записів раніше за рядки клієнтів — той самий
  порядок, що в змінах записів (запис → клієнт → `tenants`). Нова таблиця з ПД клієнта — і в `EraseClient`, і в тесті
  `ClientEraseTest` (він шукає ПД у кожній таблиці схеми). AI-таблиці (ходи, кроки, сирі запити, голосові входи й аудіо,
  плани й пункти, правки) чистить SECURITY DEFINER `scrub_client_ai_data()` через `Ai\Actions\EraseClientAiData` — першою
  в `EraseClient`, поки ім'я й телефон клієнта ще на місці; нова AI-таблиця з ПД — туди ж і в фікстуру `aiTracesOf()`.
- Статистика (арх. 7.22) — лише агрегати в БД: модуль Booking рахує їх у `Booking\Contracts\AppointmentStatistics`, Reporting
  додає період у поясі тенанта й похідні показники (`Reporting\Contracts\Statistics` — і для API, і для агента). Усі показники
  прив'язано до `starts_at` у періоді; новий показник — у тому самому контракті, а не окремим запитом з Reporting до таблиць Booking.
- Вкладені масиви в ресурсах API — `collect(...)->map(fn (...): array => [...])->values()->all()`, а не `array_map`: інакше Scramble
  описує елементи як `{}`.
- Ідентифікатор у шляху API — `->where(['param' => RoutePatterns::UUID])` (UUID у нижньому регістрі; не-UUID до БД не доходить,
  інакше 22P02 → 500). Довідникові списки (послуги, довідник) — без пагінації, решта списків — курсорні сторінки.
- Адреси публічних сторінок тенанта — лише `Tenants\Support\TenantLinks` (з `PUBLIC_BASE_URL`); мітки `src` — `Booking\Enums\ReferralSource`.
  Purge HTML після змін — задача `Platform\EdgeCache\PurgeEdgeCache`, яку ставить синхронний слухач доменної події (зразок —
  `TenantProfileChanged` → `PurgeTenantPages`); без `CLOUDFLARE_*` purge лише пишеться в журнал.
- Realtime (арх. 7.7, `docs/spike-1.1.S1.md`): хаб — Mercure **1.x** у FrankenPHP (токени RFC 9068 `typ: at+jwt` з
  `authorization_details`, підписка `match=`/`match_urlpattern=`, а не 0.x `mercure.subscribe`/`topic=`). Подію публікує лише задача
  `Platform\Realtime\PublishRealtimeUpdate`, яку ставить синхронний слухач доменної події (зразок — `Booking\Listeners\PublishCalendarChanged`);
  топіки — лише `RealtimeTopics` (усі з тенантом, усі приватні), токени — лише `MercureTokens` (виняток — події ходу агента, нижче). Нова подія — тип і дані в арх. 7.7;
  у дані не кладіть нічого, що не можна показати кожному, хто має право хоча б на один із топіків (альтернативні топіки). Права токена
  підписника — `Identity\Actions\IssueRealtimeToken` за `Member::staffScope()`. Директиви хаба — `MercureHub::directives()` (Octane бере їх
  з `octane.mercure`); `MercureIsolationTest` запускає справжній хаб з бінарника FrankenPHP, тож Pest — лише в контейнері.
- Публічні сторінки — `routes/public.php` (група `public`: без сесії, cookies і CSRF; HTML кешується на edge, тож нічого персонального).
  Сторінки помилок — `resources/views/errors` (українською, `resources/lang/uk/errors.php`); кожна стандартна сторінка Laravel має пару
  (`ErrorPagesTest`).
  Дані іншого модуля для сторінки — через контракти (`BookingPageQuery`). Bootstrap-JSON острівця і `resources/js/booking/bootstrap.ts`
  змінюються разом.
- Лендінг і портфоліо (арх. 7.23) змінюються лише через Actions модуля Tenants (`UpdateLandingDraft`, `PublishLanding`,
  `SetLandingPhoto`, `Add|Update|DeletePortfolioItem`, `ReorderPortfolio`, `CompleteLandingImage`) під блокуванням рядка
  `tenant_landing` (`LandingRows::lock()`): ним же тримається ліміт 30 фото. Сторінка `/{slug}` показує лише `published`
  (до першої публікації — типовий вміст з noindex). Фото — лише через `LandingMedia` (диски `media` і `media-originals`),
  обробка — лише в черзі `media` (`ProcessLandingImage` → `Platform\Media\ImageProcessor`), не в HTTP-воркері; файли
  видаляються після коміту (`afterCommit`). Видиму без публікації зміну (портфоліо, готове фото) супроводжує `LandingChanged`.
- Slug змінює лише `PATCH /tenant` (`UpdateTenantProfile`): глобальні lock-и `TenantLocks::slugsExclusive()`, перевірка
  `tenant_slug_taken()`, старий slug — у `tenant_slug_history`. HTML-сторінки — middleware `tenant.slug:redirect` (старий
  slug — 301), публічний API — `tenant.slug` (старий slug — синонім). Новий маршрут сторінки `/{slug}/…` — з
  `TenantSlug::ROUTE_PATTERN` і `tenant.slug:redirect`.
- Inline-код публічних сторінок (`<style>`, `<script>` без `src`) — лише через `Platform\Http\Csp\ContentSecurityPolicy`
  (`inlineStyle()`/`inlineScript()` у контролері): CSP дозволяє його хешем саме цього рядка (арх. 11.12). Блоки даних
  (`application/json`, `ld+json`) хешу не потребують. Острівці — без eval (`jitless.ts` першим імпортом входу).
- Акцент майстра — лише `Tenants\Support\AccentColor` → `AccentTokens::css()` inline-стилем після `public.css`; у розмітці —
  лише токени (`bg-accent`, `text-on-accent`). Тести з фото — `Storage::fake()` обох дисків і `Tests\Support\Media\TestPhotos`
  (файл із вмістом: тип визначається за вмістом, як у справжньому запиті, а не за розширенням, як в `UploadedFile::fake()`).
- Острівець запису (`resources/js/booking`): тексти — лише в `lang/` (`uk.ts`; лише сторінки керування — `uk-manage.ts`);
  кольори, шрифт і радіуси — токени `resources/css/public.css` (стандартної палітри Tailwind немає), без довільних значень
  на кшталт `text-[13px]`; ref-и називати `…Ref` (правила react-hooks 7).
  До середовища (історія браузера, кнопки основної дії, сторонні посилання, завантаження файлів) — лише через `platform/` (`Platform`,
  арх. 11.10): у Mini App (2.4.2) ті самі компоненти працюватимуть з `TelegramPlatform`. Вибір і ціни (основна чи комбо, додаткові,
  майстер чи «будь-який», «від …») — лише `catalog.ts`; правила мають збігатися з серверними (`BookingTargets`, `forStaffMembers()`).
- Керування записом за посиланням `/b/{code}` (арх. 11.11): тенант і запис — лише middleware `tenant.manage_code`
  (після `throttle:public-manage`, щоб перебір кодів рахувався до БД), id запису — `TenantFromManageCode::appointmentId()`;
  маршрути з кодом у шляху — `secret.url` (no-store, `Referrer-Policy: no-referrer`, noindex на будь-якій відповіді). Код
  у шляху маскують `deploy/Caddyfile` (`multi_regexp` разом із `q`/`cursor`/`authorization`) і `SecretRedactor`. Клієнт
  (актор `ActorKind::isClient()`) змінює й скасовує запис лише до його початку — перевірку роблять самі Actions.
  Острівець — окремий вхід Vite `manage.tsx` зі спільними чанками; тексти лише цієї сторінки — `lang/uk-manage.ts`, щоб не
  потрапляли в JS сторінки запису (бюджет кожного острівця — `npm run size -- --strict`).
- E2E студії йде на демо-студії `demo:seed --studio` (`Ops\Support\DemoStudio`): її константи й `tests/e2e/env.ts` (`demoStudio`)
  змінюються разом.
- Облік витрат (арх. 8.9, 8.11): кожен платний виклик (LLM, STT, SMS, інше) — лише через `Billing\Contracts\CostMeter`
  (`meter()` поза транзакцією: перевірка під `FOR UPDATE` балансу → виклик → факт; оцінка — `CostEstimator`). Кредити й ліміти
  змінюються лише Actions модуля Billing (`credit_ledger` і `credit_allowances` — append-only, баланс — під
  `CreditBalances::lock()`, він же робить перехід періоду). Суми — цілі мікродолари/кредити, десяткові рядки — `Support\Decimal`,
  без float. Майстру — лише відсотки (`CreditUsage`), ніяких сум у текстах сповіщень і в API майстра.
- AI (арх. 8.2–8.4, задача 1.5.2): виклики LLM і STT — лише через `Ai\Contracts\AgentGateway` / `SttGateway` (SDK `laravel/ai`
  поза модулем Ai не використовуйте; інструменти агента — `Ai\Contracts\AgentTool`). Моделі ролей — `config/ai.php`
  (`ai.roles.*`), а не в коді; параметри запиту — лише з каталогу через `RequestParams` (`required`/`optional` ролі,
  `temperature`/`top_p` заборонені). Після зміни моделей — `ai:check-model-params`, `ai:catalog-snapshot` і коміт
  `resources/ai/catalog-snapshot.json` (CI перевіряє ланцюжки на ньому). Акаунт OpenRouter — «лише ZDR»: ендпоінти з
  `safety_retention` не рахуються. Ключі — лише з оточення; заглушка `AI_DRIVER=stub` — лише local/testing (`AiDriver`).
  Тести шлюзу — фейковий HTTP-транспорт `Tests\Support\Ai\OpenRouterFake` (відповіді за документацією OpenRouter) і
  `Sleep::fake()` для пауз повтору; каталог моделей у тестовій БД — `OpenRouterFake::catalog()`.
- Розпізнавання мовлення (арх. 8.3, 8.13, задача 1.5.3): запит STT будує лише `Ai\Support\SttTranscriber` (той самий для
  `SttGateway` і бенчу `ai:stt-bench` — бенч має міряти те, що шле робота); keyterms — лише з `VocabularyBuilder::for($member)`
  (видимість учасника, ≤ 500 по ≤ 50; порядок важливий — Nova-3 і Android беруть перші 100). Нове джерело імен чи послуг для
  словника — і в `VocabularyBuilder`, і подія, що скидає кеш (`Ai\Listeners\ResetVocabulary`). Аудіо — лише через
  `Actions\StoreVoiceInput` (диск `voice`, `retention_until`, файл видаляється при відкаті), розпізнавання збереженого входу —
  `Support\VoiceRecognition` поза транзакцією. Тести з аудіо — `Storage::fake('voice')` і фікстури
  `tests/Support/Media/audio` (синтетичний AAC). Набір фраз бенчу й звіти — у `storage/app/private`, не в git (ПД).
- Агент майстра (арх. 8.5, 8.14, задача 1.5.5): хід — лише `Ai\Agent\MasterTurn` у задачі `RunMasterTurn` (черга `ai-master`, одна
  спроба; БД короткими блоками, LLM і STT між ними), прийом — `Ai\Actions\StartMasterTurn` під `TenantLocks::agentTurns()`. Інструмент
  агента — підклас `Ai\Agent\Tools\MasterTool` у `MasterToolset::TOOLS`: дані інших модулів — лише через їхні контракти, тенант і учасник —
  з `MasterContext`, а не з аргументів моделі; ідентифікатори для моделі — лише ref сесії (`ToolRefGuard`), uuid моделі не віддаються;
  `master_ref` — лише власниці (`master_not_allowed`); очікувана помилка — `ToolError` (`{ok: false, error, message_uk}`); текст від
  клієнта — лише через `Agent\UntrustedText` (`comment()` → `untrusted_text`; ім'я поруч із `c_ref` перевіряє `MasterTool`, у промпті —
  `UntrustedText::modelName()`), нове вільне поле від клієнта — туди ж і в евристики `Ai\Guard\InjectionHeuristics` (арх. 8.16, задача
  1.5.8); телефони — лише `phone_tail`. Canary-токен (`{{canary}}` у `system.md`) не прибирати: його ловить `CanaryGuard`. Картка відповіді будується лише з даних інструментів (`present()`), текст
  моделі в неї не потрапляє. Події ходу `turn.*` публікує сама задача ходу через `Agent\TurnEvents` (виняток із правила «лише
  `PublishRealtimeUpdate`»: порядок подій ходу). Тексти промпту — `resources/prompts/master/system.md` і `agent.prompt.*` у
  `resources/lang/uk/agent.php` (рядок команди шукає заглушка — `StubTextGateway::command()`); зміна промпту чи схем інструментів
  змінює `prompt_version`/`tools_version` ходу. Нова фраза для dev — правило в `resources/ai/stub-scenarios.json` (підстановки дат, ref
  каталогу й результатів); перевірити хід з консолі — `ai:master-turn {slug} --phrase=…`. Тести — кабінет `Tests\Support\Ai\MasterScenario`
  (арх. 8.5.7) і `OpenRouterFake`; jsonb переставляє ключі — у порівняннях з `agent_steps` порядок ключів не важить.
- План дій агента (арх. 8.15, задача 1.5.6): агент змінює дані лише пропозиціями — підклас `Agent\Tools\ProposalTool` додає пункти в
  чернетку ходу (`PlanDraft`) і нічого не змінює; новий тип пункту — випадок `PlanItemType` (і CHECK), обробник
  `Plan\Items\*Handler` (scope для lock-ів, preview для картки, apply через доменну Action, blocks) у `Plan\ItemHandlers`, а зворотна
  операція його рядків журналу — у `Plan\Inverses`. Виконує пункти лише `Plan\PlanRunner`: пробний прогін — ті самі Actions у
  точці збереження з відкатом (`dryRun` в Actions немає), виконання — групами в точках збереження під `TenantLocks::forPlan()`
  (усі lock-и до повторної перевірки). Поля плану в `action_log` пише `Platform\Audit\ActionLogScope` під час вставки (журнал
  append-only). Картка — лише `CardRenderer` з `validation.preview` пунктів (текст моделі — лише в чернетці розсилки), кожен блок
  з `fallback_text`. Розсилка етапу 1 outbox не пише (ручні `contact_action`).
- Журнал дій (`GET /action-log`, арх. 8.18, задача 1.6.6): лише `Ai\Journal\ActionLogFeed` (вибірка, видимість —
  `Ai\Policies\ActionLogPolicy`) і `ActionLogText` (тексти — `resources/lang/uk/action_log.php`). Нова операція в
  `action_log` — заголовок `action_log.op.<операція>` (інакше падає `ActionLogTest`). Імена в текстах — лише живі дані через
  контракти у видимості учасника (`StaffAppointments::digestsOf()`, `ClientDirectory::visibleSummaries()`), ніколи з
  `before`/`after`; клієнтка — коротким ім'ям, без телефонів і нотаток. Стан «можна відкотити» — ті самі правила, що в
  `UndoPlan` (`PlanUndo::refusalGiven()`): змінюєте правила відкату — змінюйте їх там, а не в журналі.
- Evals агента майстра (арх. 8.10, 8.17, задача 1.5.7): кейси — `evals/datasets/*.jsonl` (ключі фікстур `evals/fixtures/*.json`,
  формат — `evals/README.md`; `EvalDatasetTest` перевіряє кожен рядок і ключі), кабінет кейсу будує лише `Ops\Contracts\EvalFixtures`
  (ті самі Actions, годинник переводиться для записів у минулому), хід і оцінка — `Ai\Evals\EvalRunner`/`EvalScorer`.
  `/internal/ai-eval/*` (`routes/internal.php`) реєструється лише в `APP_ENV=eval`; там дозволена й заглушка AI. Новий тип пункту
  плану — і в нормалізацію `EvalRunner::item()`. Змінили промпт, інструменти чи план — `docker compose -f deploy/compose.ci.yaml
  --profile evals run --rm evals`: на заглушці кожен кейс із `evals/baselines/ci.json` має проходити (інакше CI падає); свідома
  зміна — `--update-baseline` і коміт бази. Ключ prod у CI й workflow — ніколи (`evals/scripts/check-keys.mjs`).
- Канали (арх. 13.6, задача 2.1.1): драйвер каналу — лише `Messaging\Contracts\ChannelDriver`, зареєстрований у `config/channels.php`
  (`drivers`); без стану, секрети розшифровує сам у момент виклику API каналу. Вхідне — лише конвеєр: вебхук (`routes/webhooks.php`,
  `tenant.channel_account`) → `RecordInboundEvents` → `ProcessInboundEvent` → `HandleInboundEvent`; ідентичність і склейку за
  телефоном робить лише `Clients\Actions\ResolveChannelIdentity` (нових клієнтів не створює), прив'язку майстром —
  `Link|UnlinkChannelIdentity`. `conversations.client_id` веде тригер БД — не оновлюйте його вручну. Що бачить клієнт у каналі —
  `Booking\Contracts\IdentityBookings` (`candidate`/`unlinked` — лише записи з `appointments.channel_identity_id`). Реакція на
  нове повідомлення (Mercure, push, агент, охоронець) — синхронний слухач `Messaging\Events\MessageReceived`. Тести каналів —
  `Tests\Support\Messaging\{Channels, FakeChannelDriver}` і JSON-фікстури Bot API. Нова таблиця каналів з ПД — у
  `EraseIdentityConversations`/`EraseClient` і `ClientEraseTest`.
- Скринька розмов (арх. 13.7, задача 2.1.3): читання — лише `Messaging\Support\ConversationViews`, видимість — лише
  `ConversationAccess` (власниця — усі, майстер студії — розмови клієнток, яких бачить у картках; те саме для API, адресатів
  `inbox.attention` і топіків realtime). Розмову змінюють лише Actions модуля Messaging під `ConversationRows::lock()` і кожна
  зміна дає `ConversationChanged` (→ realtime `conversation.message`). Хто відповідає на нове повідомлення — лише
  `Actions\RouteInboundMessage` (слухач `MessageReceived`); клієнтський агент (2.5) вмикається через `Ai\Contracts\ClientAgent::available()`.
  Відповідь майстра — `SendStaffReply` (канал перевіряє `ReplyChannels`, доставку — `ReplyDelivery` одна спроба на задачу; до
  outbox 2.1.2). Сповіщення учасникам — `Notifications\Actions\NotifyStaffMembers` (стрічка, realtime `notification.created`,
  push лише з `notifications.push.enabled`); текст сповіщення з ім'ям клієнтки — і в `ForgetConversationNotifications` (client:erase).
  Моменти курсорів скриньки й стрічки — сирі рядки PostgreSQL з мікросекундами: сторінкою йдуть рядки, подання — окремо.
- Секрети каналів (токени ботів, арх. 13.2.1): у БД — лише через каст `Platform\Security\Casts\EncryptedChannelSecret` або
  `ChannelSecretsEncrypter` (шифротекст прив'язаний до `id` рядка — задайте його до секрету); у коді — `ChannelSecret`
  (`reveal()` лише в момент виклику API, у задачі черги — тільки id акаунта). Ключ — `CHANNEL_SECRETS_KEY` (без нього сервер
  не стартує, `ChannelSecretsKeyCheck`); новий заголовок чи параметр із секретом — у `SecretRedactor`, фільтр журналу
  доступу `deploy/Caddyfile` і `AccessLogTest`. Sentry — лише через `config/sentry.php` зі `SentryScrubber`.
- Сповіщення майстру — лише `Notifications\Actions\NotifyTenantOwners` (власниці) або `NotifyStaffMembers` (обрані учасники):
  стрічка `staff_notifications` у транзакції тенанта, після коміту — realtime `notification.created` і push через `StaffPush`, лише
  якщо `notifications.push.enabled` (`STAFF_PUSH_ENABLED`; до FCM — false); вид — `StaffNotificationType` (звірено з CHECK). Алерти власнику системи — `OwnerAlerts`
  (журнал і пошта), без ПД.
- npm-пакети ставити лише в контейнері (`node_modules` спільна з хостом, нативні пакети — для Linux). Після `npm run build` у dev
  перезапустити `app`: Octane тримає manifest Vite у пам'яті. Playwright запускається з хоста (`npx playwright test`, `E2E_BASE_URL`).
- Перед комітом: `composer lint`, `composer analyse`, Pest (Unit, Feature, Arch), `npm run lint`, `npm run typecheck`, `npm test` — у CI-образі
  або в dev-контейнері `app`; після змін острівця — ще Playwright проти dev.
- Повідомлення комітів — лише опис зміни, без трейлерів і підписів.
