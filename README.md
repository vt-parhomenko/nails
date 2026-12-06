# nails-android

Android-застосунок майстра (архітектура: `../docs/architecture.md`, розділи 2.4 і 10, реалізацію 1.4.1 описано в 10.13; план: `../docs/implementation-plan.md`, задачі 1.1.S3, 1.1.9 і 1.4.1).

Зараз є: вхід за телефоном і одноразовим кодом; нижня панель «Сьогодні» | «Ще» зі стеком на кожну вкладку; «Сьогодні» — записи дня з календаря сервера з кешем у Room (видно без мережі, банер «Офлайн»), pull-to-refresh, свайп між днями; «Ще» — обліковий запис, версія, вихід; екран «Оновіть застосунок» на 426. Решта екранів віхи 1.4 додається в задачах 1.4.2–1.4.10 у вже створені модулі.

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
| Те саме, що CI | `./scripts/check-design-tokens.sh && ./gradlew lint test assembleDebug` |
| Debug-APK | `./gradlew assembleDebug` → `app/build/outputs/apk/debug/app-debug.apk` |
| Unit-тести (debug-варіанти + JVM-модулі) | `./gradlew test` |
| Lint усіх модулів | `./gradlew lint` |
| Оновити lock-файли після зміни залежностей | `./gradlew resolveAndLockAll :build-logic:convention:resolveAndLockAll --write-locks` |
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
Фізичний телефон із локальним сервером: `adb reverse tcp:8080 tcp:8080` і `-Pnails.apiBaseUrl.debug=http://localhost:8080/`.

Тестовий акаунт локального сервера (dev-стек `nails-server` готує його сам, README сервера): номер `0501234567`, постійний
код `000000` — демо-кабінет `demo` з послугами, графіком пн–пт і записами на найближчі робочі дні. Код діє лише в dev
(`APP_ENV=local`); на staging код видає оператор (`auth:login-code`).

## Модулі

Модулі арх. 10.2. Фічі не залежать одна від одної: свої екрани кожна реєструє функцією `EntryProviderScope<NavKey>.xxxEntries()`, яку викликає `:app`, а в чужі екрани переходить через `Navigator` з `:core:ui`.

| Модуль | Зміст |
|---|---|
| `build-logic` | Convention-плагіни: `nails.android.application`, `.library`, `.compose`, `.feature`, `.hilt`, `.room`, `nails.jvm.library` |
| `:app` | `Application`, `MainActivity`, `AppViewModel` (вхід / вкладки / «Оновіть застосунок», ViewModel-и екранів на одну сесію), вкладки й стеки Navigation 3 (`navigation/`), конфігурація з `BuildConfig` |
| `:core:model` | Чисті Kotlin-моделі (`Appointment`, `Calendar`, `Session`, `Me`, `TenantUi`, `Cached`), нормалізація телефону `UaPhone` |
| `:core:network` | Retrofit/OkHttp, `X-App-Version`, Bearer, мапінг `problem+json` → `ApiError` (`Problem.extensions`, каталог `ProblemCode`), `ServerStatus` (сервер відповідає? потрібне оновлення?), `MasterNetworkDataSource` |
| `:core:database` | Room 3: кеш останніх відповідей `GET /calendar` («Сьогодні», «Тиждень»), схема в `schemas/` |
| `:core:datastore` | `SessionStore`: токен, профіль з `GET /me` і `device_id` у DataStore, зашифровані Tink AEAD з ключем в Android Keystore |
| `:core:data` | `SessionRepository`, `CalendarRepository` (кеш + мережа), `AppointmentsRepository` (онлайн), `RefreshCoordinator`, `ConnectivityMonitor`, очищення кешу акаунта |
| `:core:designsystem` | Тема Material 3: кольори, типографіка, форми й відступи токенами (арх. 1.5); `StateMessage`, `ButtonProgress` |
| `:core:ui` | Спільне для екранів: `UserError` (тексти помилок), `OfflineBanner`, `LocalNetworkStatus`, `LocalTenantUi`, `Navigator`, `UpdateRequiredScreen`, `UkFormats` |
| `:core:testing` | Фейки для тестів фіч: `FakeSessionRepository`, `FakeCalendarRepository`, `FakeRefreshCoordinator`, `FakeConnectivityMonitor`, `MainDispatcherRule`, `TestCalendar` |
| `:feature:auth` | Екран «Вхід» |
| `:feature:schedule` | «Сьогодні»; далі «Тиждень», деталі й форма запису, «Записи» (1.4.2) |
| `:feature:settings` | Корінь вкладки «Ще»; далі профіль, лендінг, налаштування (1.4.5), «Поділитись» (1.4.10) |
| `:feature:clients` | Порожній: клієнти (1.4.3) |
| `:feature:services`, `:feature:rules` | Порожні: послуги, графік і правила (1.4.4) |
| `:feature:stats` | Порожній: статистика (1.4.5) |
| `:feature:agent` | Порожній: голосовий шар (віха 1.6) |
| `:feature:inbox` | Порожній: розмови (етап 2) |

Що застосунок читає з API майстра і як реагує на помилки: `docs/api-contract-v0.md` (звірено з сервером 1.1.8 і 1.2.7; повний контракт — `openapi/openapi.json` сервера й арх. 7.12–7.15). Висновок спайку збірки: `docs/spike-1.1.S3.md`. Правила для агентів і розробників — `AGENTS.md`.
