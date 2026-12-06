# nails-android

Android-застосунок майстра (архітектура: `../docs/architecture.md`, розділи 2.4 і 10; план: `../docs/implementation-plan.md`, задачі 1.1.S3 і 1.1.9).

Зараз це каркас: вхід за телефоном і одноразовим кодом та екран «Сьогодні» зі списком записів дня онлайн (pull-to-refresh, свайп між днями).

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
| Оновити lock-файли після зміни версій | `./gradlew resolveAndLockAll :build-logic:convention:resolveAndLockAll --write-locks` |
| Зупинити демон | `./gradlew --stop` |

Пам'ять обмежено в `gradle.properties` (`-Xmx2g`, 2 воркери, Kotlin компілюється в демоні).

## Налаштування збірки

Усе тимчасове зібрано в `gradle.properties`:

| Властивість | Значення зараз | Примітка |
|---|---|---|
| `nails.applicationId` | `ua.example.nails` | Тимчасовий. Остаточний треба визначити **до першого завантаження в Google Play** |
| `nails.appName` | `Nails` | Тимчасова назва, замовник обере пізніше |
| `nails.versionCode` / `nails.versionName` | `1` / `0.1.0` | `versionCode` іде в заголовок `X-App-Version` |
| `nails.apiBaseUrl.debug` | `http://10.0.2.2:8080/` | Хост-машина з емулятора. Debug дозволяє HTTP лише для `10.0.2.2`, `localhost`, `127.0.0.1` |
| `nails.apiBaseUrl.release` | `https://api.example.ua/` | Заглушка до появи домену |

Перевизначити без правки файлу: `./gradlew assembleDebug -Pnails.apiBaseUrl.debug=https://api.staging.example.ua/`.
Фізичний телефон із локальним сервером: `adb reverse tcp:8080 tcp:8080` і `-Pnails.apiBaseUrl.debug=http://localhost:8080/`.

## Модулі

| Модуль | Зміст |
|---|---|
| `build-logic` | Convention-плагіни: `nails.android.application`, `.library`, `.compose`, `.feature`, `.hilt`, `.room`, `nails.jvm.library` |
| `:app` | `Application`, `MainActivity`, корінь навігації (Navigation 3), конфігурація мережі з `BuildConfig` |
| `:core:model` | Чисті Kotlin-моделі (`Appointment`, `Session`, `Me`), нормалізація телефону `UaPhone` |
| `:core:network` | Retrofit/OkHttp, `X-App-Version`, Bearer, мапінг `problem+json` → `ApiError`, `MasterNetworkDataSource` |
| `:core:datastore` | `SessionStore`: токен і `device_id` у DataStore, зашифровані Tink AEAD з ключем в Android Keystore |
| `:core:data` | `SessionRepository`, `AppointmentsRepository`, `SessionTokenProvider` |
| `:core:designsystem` | Тема Material 3: кольори, типографіка, форми й відступи токенами (арх. 1.5); спільні компоненти `StateMessage`, `ButtonProgress` |
| `:feature:auth` | Екран «Вхід» |
| `:feature:schedule` | Екран «Сьогодні» |

Що застосунок читає з API майстра і як реагує на помилки: `docs/api-contract-v0.md` (звірено з сервером 1.1.8; повний контракт — `openapi/openapi.json` сервера й арх. 7.12). Висновок спайку збірки: `docs/spike-1.1.S3.md`.
