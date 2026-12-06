# nails-android

Android-застосунок майстра (архітектура: `../docs/architecture.md`, розділи 2.4 і 10, реалізацію 1.4.1 описано в 10.13, розклад і записи 1.4.2 — у 10.14, клієнтів 1.4.3 — у 10.15, послуги, графік і правила 1.4.4 — у 10.16, кольорові схеми 1.4.12 — у 10.17, «Поділитись» 1.4.10 — у 10.18, realtime 1.4.7 — у 10.19, лендінг, профіль, статистика й налаштування 1.4.5 — у 10.20, віджет розкладу 1.4.11 — у 10.21, тести й release-збірка 1.4.9 — у 10.22; план: `../docs/implementation-plan.md`, задачі 1.1.S3, 1.1.9, 1.4.1–1.4.5, 1.4.7, 1.4.9–1.4.12).

Зараз є: вхід за телефоном і одноразовим кодом; нижня панель «Сьогодні» | «Клієнти» | «Ще» зі стеком на кожну вкладку; «Сьогодні» — день з робочим часом, записами, перервами, вільним часом (дотик — новий запис) і лінією «Зараз» (минулі записи приглушені кольором), банер «Очікують підтвердження», чипи майстрів для власника студії, свайп між днями, pull-to-refresh, кнопка «Поділитись» (лист: посилання на запис через системне меню, QR-код на весь екран з максимальною яскравістю, QR картинкою 2048 × 2048 у Галерею, Viber, Instagram і посилання для біо, Telegram-бот — коли сервер його віддасть; працює без мережі з останньої відповіді); «Тиждень» — сім колонок, дотик відкриває день; «Сьогодні» й «Тиждень» видно без мережі з кешу Room під банером «Офлайн», а кнопки змін неактивні; деталі запису з усіма діями (підтвердити, відхилити, перенести, скасувати, виконано з сумою, не прийшов, нотатка); новий запис і перенесення з пошуком клієнта, послугою й додатковими, вільними вікнами (зірка — їх бачать і клієнти; у перенесенні власний час запису теж вільний) і будь-яким іншим часом з попередженням; «Записи» з фільтрами й пошуком; «Клієнти» — пошук («Лєна» знаходить Олену), фільтр «Чорний список», картка з історією записів, нотатками, чорним списком і причиною, «Записати», новий клієнт і зміна даних, «Об'єднати» і «Роз'єднати» (чорний список і склейка — лише власнику); «Ще» — обліковий запис, «Статистика», «Послуги», «Графік роботи», «Правила запису», «Лендінг», «Профіль», «Налаштування», версія, вихід; «Статистика» — тиждень, місяць чи рік: записи за статусами, скасування (ким), неявки, виручка й середній чек, популярні послуги, звідки записи (QR-код, посилання й Instagram окремо), нові й повторні клієнти, власнику студії — розріз за майстрами, кредити AI і SMS у відсотках; «Лендінг» — адреса сторінки, обкладинка й аватар (фото з галереї готуються на телефоні: JPEG без EXIF), підзаголовок і опис, колір акценту, блоки, контакти й послуги (показ і порядок), індексація, «Зберегти» і «Опублікувати», «Портфоліо» (до 30 фото, підпис, порядок, видалення); «Профіль» — назва, місто, адреса й точність її показу, публічний телефон, Instagram, Viber; «Налаштування» — профіль, кредити у %, для власника «Режим роботи» соло / студія (одразу змінює інтерфейс: чипи майстрів, вибір майстра, «Майстри»), у студії — «Майстри» (порядок «Вище» / «Нижче», ім'я, опис, колір у розкладі, онлайн-запис, робота в студії; нових майстрів поки додає оператор), кольорова схема (фіолетова — типова, рожева, синя, зелена, сіра) і тема (як у системі, світла, темна), діють одразу на весь застосунок і зберігаються на телефоні, сповіщення (системні налаштування), голос (сервер чи Android, утримувати чи натиснути — заготовка до віхи 1.6); «Послуги» — за категоріями довідника, порядок і ввімкнення в меню, нова послуга з пошуку в довіднику (за назвою й синонімами) або своя, тип, тривалість, ціна, перерва після, склад комбо, додаткові (або до яких послуг пропонувати додаткову), розмовні назви, для власника студії — хто виконує й за якою ціною й тривалістю; «Графік роботи» — тижневий шаблон із кількома проміжками й перервами на день з дати, майбутні версії, винятки (вихідний, інші години, додатковий час, зайнятість) на дату чи період; «Правила запису» — підтвердження, крок, ущільнення, мінімальний час, горизонт, перерви, «будь-який майстер», нагадування й періоди з іншими правилами (послуги й правила змінює лише власник); екран «Оновіть застосунок» на 426; події сервера в реальному часі (Mercure SSE, лише поки застосунок відкритий): запис, зроблений на сторінці запису чи з іншого пристрою, з’являється на відкритому екрані без оновлення; віджет «Розклад» на робочий стіл — «Сьогодні», «Завтра» і «Тиждень» перемикаються прямо у віджеті (записи з часом, клієнтом і послугою, вільний час; у тижні — кількість записів і зайнятість по днях), дані з кешу «Сьогодні»/«Тиждень», оновлення після синхронізації застосунку, на події realtime і раз на 30 хв у фоні (WorkManager), позначка «Оновлено о …», дотик відкриває запис чи день, кольорова схема й тема застосунку; без входу — лише «Увійдіть», після виходу дані з віджета зникають. Решта екранів віхи 1.4 (push 1.4.6, вхід через SMS 1.4.8) додається у вже створені модулі.

## Вимоги

- **JDK:** нічого ставити не треба. Wrapper запускається на будь-якій Java 17+, а демон Gradle працює лише на Temurin 21.0.13.1+2: Gradle сам завантажує його в `~/.gradle/jdks` за `gradle/gradle-daemon-jvm.properties`.
- **Android SDK** з пакетами `platforms;android-37.1` і `build-tools;36.0.0`:
  ```
  sdkmanager "platforms;android-37.1" "build-tools;36.0.0"
  ```
  Шлях до SDK — у `local.properties` (`sdk.dir=...`, файл не комітиться) або в `ANDROID_HOME`.

## Команди

| Що | Команда |
|---|---|
| Те саме, що CI (джоб `build`) | `./scripts/check-design-tokens.sh && ./gradlew lint test assembleDebug` |
| Release-збірка, як у CI (джоб `release`; без ключа — непідписана) | `./gradlew :app:bundleRelease :app:assembleRelease && ./scripts/check-release-apk.sh` → `app/build/outputs/bundle/release/app-release.aab`, `app/build/outputs/apk/release/` |
| Debug-APK | `./gradlew assembleDebug` → `app/build/outputs/apk/debug/app-debug.apk` |
| Unit-тести (debug-варіанти + JVM-модулі) | `./gradlew test` |
| Lint усіх модулів | `./gradlew lint` |
| Оновити lock-файли після зміни залежностей | `./gradlew resolveAndLockAll :build-logic:convention:resolveAndLockAll --write-locks` |
| Перегенерувати палітри кольорових схем (Node 24; результат комітиться, збірці Node не потрібен) | `cd scripts/palettes && npm ci && npm run generate` |
| Скриншоти ключових екранів у кожній схемі й режимі (пишуться разом з `test`) | `build/outputs/screenshots/<екран>/<схема>-<режим>.png` у модулі екрана |
| Перевірка дій із записами, клієнтами, послугами, графіком, правилами, «Поділитись» і realtime проти справжнього сервера (поза CI) | `NAILS_LIVE_API=http://localhost:8091/ ./gradlew :core:network:testDebugUnitTest --tests '*LiveServerCheckTest' --rerun` |
| Показати віджет на телефоні без лаунчера (лише debug; дозвіл на прив'язку — один раз) | `adb shell appwidget grantbind --package ua.example.nails.debug && adb shell am start -n ua.example.nails.debug/ua.nails.app.debug.WidgetPreviewActivity` |
| Зупинити демон | `./gradlew --stop` |

Пам'ять обмежено в `gradle.properties` (`-Xmx2g`, 2 воркери, Kotlin компілюється в демоні). CI-команда на машині розробки: ≈ 2 хв з нуля (`--rerun-tasks`, завантажені залежності), ≈ 1 хв інкрементально.

## Налаштування збірки

Усе тимчасове зібрано в `gradle.properties`:

| Властивість | Значення зараз | Примітка |
|---|---|---|
| `nails.applicationId` | `ua.example.nails` | Тимчасовий. Остаточний треба визначити **до першого завантаження в Google Play**. Він же — сторінка в Google Play для «Оновіть застосунок» (`BuildConfig.STORE_PACKAGE`) |
| `nails.appName` | `Nails` | Тимчасова назва, замовник обере пізніше |
| `nails.versionCode` / `nails.versionName` | `1` / `0.1.0` | `versionCode` іде в заголовок `X-App-Version`; збірки, старші за `MIN_APP_VERSION` сервера, бачать лише «Оновіть застосунок» |
| `nails.apiBaseUrl.debug` | `http://10.0.2.2:8080/` | Хост-машина з емулятора. Debug дозволяє HTTP лише для `10.0.2.2`, `localhost`, `127.0.0.1` |
| `nails.apiBaseUrl.release` | `https://api.example.ua/` | Заглушка до появи домену |

Перевизначити без правки файлу: `./gradlew assembleDebug -Pnails.apiBaseUrl.debug=https://api.staging.example.ua/`.

### Підпис release

Ключ (upload key для Play App Signing) у репозиторії не лежить. Release підписується, лише якщо задано всі значення — властивостями Gradle або змінними оточення:

| Властивість | Змінна оточення |
|---|---|
| `nails.release.storeFile` | `NAILS_RELEASE_STORE_FILE` (шлях до `.jks` поза репозиторієм) |
| `nails.release.storePassword` | `NAILS_RELEASE_STORE_PASSWORD` |
| `nails.release.keyAlias` | `NAILS_RELEASE_KEY_ALIAS` |
| `nails.release.keyPassword` | `NAILS_RELEASE_KEY_PASSWORD` (якщо порожньо — пароль сховища) |

Без них `bundleRelease` дає непідписаний AAB: так перевіряються R8 і release-маніфест (pull request у CI). У CI ключ береться із секретів репозиторію `ANDROID_UPLOAD_KEYSTORE_BASE64` (`base64 < upload.jks`), `ANDROID_UPLOAD_STORE_PASSWORD`, `ANDROID_UPLOAD_KEY_ALIAS`, `ANDROID_UPLOAD_KEY_PASSWORD`; адреса API release — змінна репозиторію `NAILS_API_BASE_URL_RELEASE`. Артефакт `app-release`: AAB, APK і `mapping.txt` (мапінг R8 є й усередині AAB). Публікації в CI немає (план 1.7.6). Для перевірки на своєму телефоні підійде тимчасовий ключ: `keytool -genkeypair -keystore /шлях/поза/репозиторієм/temp.jks -storetype PKCS12 -alias temp -keyalg RSA -keysize 3072 -validity 30`.
Фізичний телефон із локальним сервером: `adb reverse tcp:8080 tcp:8080` і `-Pnails.apiBaseUrl.debug=http://localhost:8080/`.

Відкрити екран ззовні (push 1.4.6, віджет 1.4.11 і перевірка на пристрої без дотиків): `MainActivity` — `singleTop`, тож запуск поверх відкритого застосунку не створює другу копію, а приходить в `onNewIntent`:
```
adb shell am start -n ua.example.nails.debug/ua.nails.app.MainActivity --es ua.nails.extra.OPEN week --es ua.nails.extra.DATE 2026-12-07
adb shell am start -n ua.example.nails.debug/ua.nails.app.MainActivity --es ua.nails.extra.OPEN appointment --es ua.nails.extra.ID <uuid запису>
```
(`OPEN`: `appointment` з `ID`, `day` чи `week` з `DATE`; інше ігнорується.)

### Віджет на пристрої

Додати віджет на робочий стіл можна лише рукою в лаунчері. Щоб побачити справжній віджет на телефоні без дотиків, debug-збірка має `WidgetPreviewActivity`: вона прив'язує віджет так само, як лаунчер (команда — у таблиці вище; дозвіл `appwidget grantbind` дає adb), і показує його в застосунку. Далі віджет отримує ті самі оновлення й фонову роботу, що й поставлений на стіл. Примусово запустити фонове оновлення: `adb shell cmd jobscheduler run -f ua.example.nails.debug <id>` (id роботи — у `adb shell dumpsys jobscheduler | grep -A3 ua.example.nails.debug`).

### Перевірка проти сервера

Staging ще немає (1.1.10). `LiveServerCheckTest` (`:core:network`) проходить усі дії із записами справжнім мережевим шаром проти будь-якого dev-стека з демо-акаунтом: запис з `Idempotency-Key` і його повтор, 409 з альтернативами, поза графіком з підтвердженням, деталі, перенесення, 412 на застарілій версії, нотатка, скасування й заборонені після нього дії, виконано з сумою і її зміна, неявка, а також підтвердження й відхилення онлайн-записів (на час тесту правила запису тенанта перемикаються на ручне підтвердження й повертаються). Другий тест — клієнти: пошук «Лєна» → «Олена Демо», створення, зайнятий номер, PATCH і 412, чорний список, який зупиняє запис цього номера через публічний API сторінки запису (422 `contact_master`, після розблокування — 201), склейка й роз'єднання. Четвертий — «Поділитись» (1.4.10): кожне посилання з `GET /tenant/share` (`qr`, `link`, `ig`) відкриває сторінку запису, а запис через неї видно в статистиці джерел під своєю міткою. Третій — послуги, графік і правила (1.4.4): сторінку запису (`/api/public/v1/{slug}/availability/slots`) читають до зміни, тож кеш вікон сервера вже тримає стару відповідь, і одразу після неї — вихідний, інші години та їх зміна, новий тижневий шаблон з дати, довша послуга й вимкнений онлайн-запис, інші загальні правила й період; наприкінці все повертається. Шостий — профіль і лендінг (1.4.5): зміна адреси й контактів через `PATCH /tenant` одразу видна на сторінці `/{slug}` (точність «лише місто» ховає вулицю), збережена чернетка не видна до публікації, фото портфоліо обробляється й з’являється на сторінці, після видалення зникає; наприкінці все повертається. П’ятий — realtime (1.4.7): застосунок бере токен підписника (`POST /realtime/token`), відкриває SSE хаба справжнім `RealtimeClient`, а запис через публічний API сторінки запису має дати `calendar.changed` з датою запису не пізніше ніж за 3 с; з `NAILS_LIVE_PHONE_B`, `NAILS_LIVE_CODE_B` (код — `ops auth:login-code +380501234568`) і `NAILS_LIVE_SLUG_B` (`demo-studio`) тест ще й перевіряє, що токен одного тенанта не отримує подій іншого. Сьомий — «Режим роботи» й «Майстри»: соло-тенант стає студією й назад (`GET /me` іде за режимом), майстер змінюється з `If-Match` (412 на застарілій версії, 422 — вимкнути себе); з `NAILS_LIVE_STUDIO_PHONE` і `NAILS_LIVE_STUDIO_CODE` (власний код `ops auth:login-code +380501234568`: код `NAILS_LIVE_CODE_B` витрачає realtime-тест, а новий код скасовує попередній, тож цей тест запускайте окремо, `--tests '*LiveServerCheckTest.theMode*'`) — ще й те, що студію з двома активними майстрами не перевести в «соло». Перший тест ще й перевіряє, що вікна з `exclude_appointment_id` містять власний час запису. Без `NAILS_LIVE_API` тести пропускаються. Ліміт входу сервера — 10 спроб з IP за 15 хв, а повний прогін входить 8–9 разів: між прогонами на тестовому стеку можна очистити `redis-cache` (`FLUSHDB`, разом із кодами входу, тож код B видавайте після нього). Окремий стек сервера, щоб не чіпати робочий: клон `nails-server` (залежності можна скопіювати з робочої копії: `vendor`, `node_modules`, `public/build` через `cp -c -R`), у клоні в `deploy/env/dev.env` — `APP_URL` і `PUBLIC_BASE_URL` = `http://localhost:8091` (з цієї адреси хаб будує `subscribe_url`, а «Поділитись» — посилання), далі `cd deploy && APP_PORT=8091 DB_FORWARD_PORT=5442 docker compose -p nails-andqa -f compose.yaml -f compose.dev.yaml up -d app horizon` (Horizon публікує події realtime), після роботи — `... down -v`.

Тестовий акаунт локального сервера (dev-стек `nails-server` готує його сам, README сервера): номер `0501234567`, постійний
код `000000` — демо-кабінет `demo` з послугами, графіком пн–пт і записами на найближчі робочі дні. Код діє лише в dev
(`APP_ENV=local`); на staging код видає оператор (`auth:login-code`).

## Модулі

Модулі арх. 10.2. Фічі не залежать одна від одної: свої екрани кожна реєструє функцією `EntryProviderScope<NavKey>.xxxEntries()`, яку викликає `:app`, а в чужі екрани переходить через `Navigator` з `:core:ui`.

| Модуль | Зміст |
|---|---|
| `build-logic` | Convention-плагіни: `nails.android.application`, `.library`, `.compose`, `.feature`, `.hilt`, `.room`, `nails.jvm.library` |
| `:app` | `Application`, `MainActivity`, `AppViewModel` (вхід / вкладки / «Оновіть застосунок», ViewModel-и екранів на одну сесію), вкладки й стеки Navigation 3 (`navigation/`), конфігурація з `BuildConfig` |
| `:core:model` | Чисті Kotlin-моделі (`Appointment`, `Calendar`, `Client`, `Session`, `Me`, `TenantUi`, `Cached`, `Page`), нормалізація телефону `UaPhone`, вільний час дня `StaffDay.freeTime()` (спільний для «Сьогодні» й віджета) |
| `:core:network` | Retrofit/OkHttp, `X-App-Version`, Bearer, мапінг `problem+json` → `ApiError` (`Problem.extensions`, каталог `ProblemCode`), `ServerStatus` (сервер відповідає? потрібне оновлення?), `MasterNetworkDataSource`, `RealtimeClient` (SSE хаба Mercure на OkHttp SSE) |
| `:core:database` | Room 3: кеш останніх відповідей `GET /calendar` («Сьогодні», «Тиждень») і склейки клієнтів, зроблені на пристрої (для «Роз'єднати»), схема в `schemas/` |
| `:core:datastore` | `SessionStore`: токен, профіль з `GET /me` і `device_id` у DataStore, зашифровані Tink AEAD з ключем в Android Keystore; `AppearanceStore`: кольорова схема й тема пристрою, `VoicePreferencesStore`: налаштування голосу пристрою, `ShareLinksStore`: остання відповідь `GET /tenant/share` (звичайний JSON) |
| `:core:data` | `SessionRepository`, `CalendarRepository` (кеш + мережа), онлайн `AppointmentsRepository` (записи й дії; після змін перечитує кешовані дні), `ServicesRepository` (послуги, довідник, налаштування майстрів), `ScheduleRepository` (шаблон і винятки; після змін перечитує кешовані дні), `BookingRulesRepository` (правила й періоди), `ClientsRepository` (список, пошук, картка, зміни, чорний список, історія, склейка й журнал склейок пристрою), `AvailabilityRepository` (вікна майстра), `ShareRepository` (посилання «Поділитись», збережені на пристрої), `ProfileRepository` (і режим соло / студія), `StaffRepository` («Майстри»), `LandingRepository` (чернетка, фото, публікація, портфоліо), `PhotoPreparer` (фото з галереї → JPEG без EXIF), `StatsRepository` (статистика й кредити), `AppearanceRepository` (схема й тема), `VoicePreferencesRepository`, `RefreshCoordinator`, `RealtimeSubscription` (потік подій, поки застосунок на передньому плані: новий токен на кожне підключення, паузи, перечитування після обриву), `ConnectivityMonitor`, очищення кешу акаунта |
| `:core:designsystem` | Тема Material 3: кольори, типографіка, форми й відступи токенами (арх. 1.5); п'ять кольорових схем, світла й темна палітра кожної (`ColorSchemes.kt` згенеровано `scripts/palettes`, `nailsColorScheme()`); розміри віджета (`NailsWidgetTokens`) і його іконка оновлення (drawable: Glance не малює `ImageVector`); `StateMessage`, `ButtonProgress` |
| `:core:ui` | Спільне для екранів: `UserError` (тексти помилок), `OfflineBanner`, `LocalNetworkStatus`, `LocalTenantUi`, `Navigator` і ключі, які відкривають різні фічі (`AppointmentKey`, `AppointmentFormKey`, `ClientKey`, `ServicesKey`, `WorkScheduleKey`, `BookingRulesKey`), `UpdateRequiredScreen`, `UkFormats`, суми й тривалості (`Money.text()`, `durationText`, `parseHryvnias`), підписи статусів записів, вибір дати й часу (`picker/`), рядки форм (`form/`: `NumberField`, `SwitchRow`, `RadioRow`) |
| `:core:testing` | Фейки для тестів фіч: `FakeSessionRepository`, `FakeCalendarRepository`, `FakeAppointmentsRepository`, `FakeServicesRepository`, `FakeScheduleRepository`, `FakeBookingRulesRepository`, `FakeClientsRepository`, `FakeAvailabilityRepository`, `FakeRefreshCoordinator`, `FakeConnectivityMonitor`, `FakeAppearanceRepository`, `FakeShareRepository`, `FakeProfileRepository`, `FakeStaffRepository`, `FakeLandingRepository`, `FakeStatsRepository`, `FakeVoicePreferencesRepository`, `FakePhotoPreparer`, `MainDispatcherRule`, `TestCalendar`, `TestShare`, `TestLanding`, `TestStaff`; `assertDrawnInEveryScheme()` — скриншот-тест екрана в кожній схемі й режимі |
| `:feature:auth` | Екран «Вхід» |
| `:feature:schedule` | «Сьогодні» і день із тижня, «Тиждень», деталі запису з діями, новий запис і перенесення, «Записи» (1.4.2) |
| `:feature:settings` | Корінь вкладки «Ще»; «Налаштування» (оформлення 1.4.12; профіль, сповіщення, голос, кредити 1.4.5; режим соло / студія, «Майстри» і «Майстер» власника студії); «Поділитись» — лист і QR-код на весь екран, картинка QR через MediaStore (1.4.10); «Профіль», «Лендінг», «Портфоліо» (1.4.5, фото — Coil) |
| `:feature:clients` | «Клієнти», картка клієнта, новий клієнт і зміна даних, «Об'єднати» (1.4.3) |
| `:feature:services` | «Послуги» і форма послуги з довідником (1.4.4) |
| `:feature:rules` | «Графік роботи» (шаблон і винятки), «Правила запису» й періоди (1.4.4) |
| `:feature:stats` | «Статистика» (1.4.5) |
| `:feature:widget` | Віджет «Розклад» на робочий стіл (Glance 1.2.0, 1.4.11): стан із кешу календаря, вигляд, перемикання режимів, оновлення (`ScheduleWidgetSync`, WorkManager); посилання в застосунок дає `:app` (`AppScheduleWidgetLinks`) |
| `:feature:agent` | Порожній: голосовий шар (віха 1.6) |
| `:feature:inbox` | Порожній: розмови (етап 2) |

Що застосунок читає з API майстра і як реагує на помилки: `docs/api-contract-v0.md` (звірено з сервером 1.1.8 і 1.2.7; повний контракт — `openapi/openapi.json` сервера й арх. 7.12–7.15). Висновок спайку збірки: `docs/spike-1.1.S3.md`. Правила для агентів і розробників — `AGENTS.md`.
