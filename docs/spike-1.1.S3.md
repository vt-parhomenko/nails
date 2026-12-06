# Спайк 1.1.S3 — збірка Android на цільових версіях

**Дата:** 2026-12-06. **Задача плану:** 1.1.S3 (`docs/implementation-plan.md`). **Розділи архітектури:** 2.4, 10.1, 10.11, 19.

## Висновок

**Основний варіант з арх. 2.4 збирається і проходить тести. Запасний варіант (Kotlin 2.4.21 + AGP ≤ 9.3.1 або Koin) не потрібен.**

Потрібен один обхідний крок: Dagger 2.61 приносить `kotlin-metadata-jvm` 2.3.21, який не читає метадані Kotlin 2.5.0. Тому в процесорний classpath KSP явно додаємо `org.jetbrains.kotlin:kotlin-metadata-jvm:2.5.0` (версія = версії Kotlin). Без цього падає `hiltJavaCompileDebug`:

```
error: [Hilt] Provided Metadata instance has version 2.5.0, while maximum supported version is 2.4.0.
To support newer versions, update the kotlin-metadata-jvm library.
```

З цим рядком (`ksp(libs.kotlin.metadata.jvm)` у convention-плагіні `nails.android.hilt`) збірка зелена. Коли вийде Dagger із `kotlin-metadata-jvm` ≥ 2.5, рядок треба прибрати.

## Що перевірено

Мінімальний проєкт — перший коміт цього репозиторію (`Spike 1.1.S3: ...`). Модуль `:app` із:
- Hilt: `@HiltAndroidApp`, `@AndroidEntryPoint`, `@HiltViewModel`, модуль `@Provides` (KSP, агрегувальна задача Hilt увімкнена за замовчуванням);
- Room 3.0.3: `@Entity`, `@Dao` з `suspend` і `Flow`, `@Database` з експортом схеми через плагін `androidx.room3`;
- Compose BOM 2026.12.00 (Compose UI 1.13.1, Material3 1.5.0), `enableEdgeToEdge`;
- kotlinx.serialization (плагін `org.jetbrains.kotlin.plugin.serialization` 2.5.0);
- Robolectric 4.18.1: тест DAO на in-memory базі Room 3 з `@Config(sdk = [36])`.

| Перевірка | Команда | Результат |
|---|---|---|
| Версії плагінів | `./gradlew buildEnvironment` | AGP 9.5.3; KGP `2.2.10 -> 2.5.0`; KSP `symbol-processing-gradle-plugin:2.2.10-2.0.2 -> 2.3.15 (c)`; Hilt 2.61; Room3 3.0.3 |
| Збірка | `./gradlew assembleDebug` | BUILD SUCCESSFUL (з обхідним кроком вище) |
| Тести | `./gradlew testDebugUnitTest` | 2 тести, 0 падінь (Robolectric, SDK 36) |
| Lint | `./gradlew lintDebug` | BUILD SUCCESSFUL, 0 помилок, 2 попередження (немає іконки, немає data extraction rules — у каркасі виправлено) |
| Попередження Gradle | `./gradlew assembleDebug --warning-mode all --no-configuration-cache` | Жодного deprecation-попередження Gradle 9.9.3 |
| Configuration cache | будь-яка задача | Запис зберігається і перевикористовується |

### Відповіді на відкриті питання арх. 19

- **Обмеження AGP 9.5 на KSP — мінімум, а не strict.** AGP додає constraint `symbol-processing-gradle-plugin:2.2.10-2.0.2`, Gradle обирає оголошену 2.3.15 (`(c)` у `buildEnvironment`). Так само AGP тягне KGP 2.2.10, а `plugin.compose`/`plugin.serialization` 2.5.0 вирівнюють його до 2.5.0.
- **Hilt 2.61 + Kotlin 2.5.0.** Працює з обхідним кроком `kotlin-metadata-jvm:2.5.0` (див. вище). Офіційної заяви про сумісність досі немає.
- **Robolectric 4.18.1 і SDK 37.** Тест DAO пройшов і з `sdk = 36`, і без `@Config` (тоді Robolectric бере targetSdk 37 і завантажує `android-all-instrumented:17-robolectric-16653203-i7`). Проєкт за замовчуванням лишається на SDK 36 (`src/test/resources/robolectric.properties`, `sdk=36`), як і рішення арх. 10.11: офіційна підтримка Android 17 — у 4.19, яка ще beta.
- **`compileSdk 37.1`.** Задається DSL AGP 9: `compileSdk { version = release(37) { minorApiLevel = 1 } }`. Пакет SDK `platforms;android-37.1` треба встановити (`sdkmanager "platforms;android-37.1"`); локально його не було.

## Інструменти збірки

- **Gradle wrapper 9.9.3** з `distributionSha256Sum=4f2135b741f272acc88c168a52202a0a63fceee0cd61ee753da79694cd2b1e4b` (збігається з `services.gradle.org`). `gradle-wrapper.jar` збігається з офіційною контрольною сумою `621008afc4f5d59357fcf06ffa644dd5aade5e091bdc363742710445f73cdaf8`.
- **JDK для Gradle — Temurin 21.0.13.1+2,** закріплений через Daemon JVM criteria (`gradle/gradle-daemon-jvm.properties`): `toolchainVersion=21`, `toolchainVendor=ADOPTIUM` і прямі посилання `toolchainUrl.<OS>.<ARCH>` на архіви релізу `jdk-21.0.13.1+2` у GitHub Adoptium. Gradle сам завантажує JDK у `~/.gradle/jdks` і запускає на ньому демон.
  - Локальна Java 23 використовується лише для запуску клієнта wrapper — це підтримується.
  - `org.gradle.java.installations.auto-detect=false` у `gradle.properties` не дає Gradle взяти будь-яку іншу локальну JDK 21 (наприклад, з образу CI-раннера): демон працює лише на закріпленій.
  - **Обмеження:** Gradle не перевіряє контрольну суму JDK, завантаженого за `toolchainUrl`. SHA-256 архівів записано нижче для ручної перевірки.
- **Байткод — Java 17** (`compileOptions` + `jvmTarget` 17).
- **Пам'ять:** `-Xmx2g`, `MaxMetaspaceSize=1g`, `org.gradle.workers.max=2`, Kotlin компілюється в процесі демона (`kotlin.compiler.execution.strategy=in-process`), щоб не запускати окремий Kotlin-демон. Зі значенням metaspace 768m демон вичерпував metaspace і зупинявся після збірки, тому 1g.

| Платформа | SHA-256 архіву Temurin 21.0.13.1+2 |
|---|---|
| macOS aarch64 | `48067f2b7c958ed104a9d8a5749be7d25220b0a356b4d2d1bcfaab3e16ad0b14` |
| macOS x64 | `1b5eff1741bb83d32e2e19aade71452bb42e40f047c01d3e178d438304c9a26d` |
| Linux x64 | `bb8a93f9ae6e7a693b2b721e85dbeff26ae1a77447985a8d7afcdd9c7cf6222e` |
| Linux aarch64 | `8c72816a6b308842d5ed1f13e5826b69c567da4784f7238d7e800efa71fe54b1` |
| Windows x64 | `bbebea1469996b276683c9299c227b294f85c847039c82633218186a4ad4fbf2` |

## Версії, перевірені в реєстрах 06.12.2026

Усі версії арх. 2.4 існують у Google Maven / Maven Central і є останніми стабільними на дату перевірки, крім позначених:
- Robolectric 4.18.1 — остання стабільна (4.19-beta-1 — beta).
- Room3 3.0.3 — остання стабільна (3.1.0 — alpha).
- Lifecycle 2.11.1, Navigation3 1.2.2 — останні стабільні (2.12 / 1.3 — alpha).
- Android SDK Platform 37.2 теж уже стабільна, але Compose BOM 2026.12.00 вимагає саме 37.1; лишаємо 37.1.

## Що лишилося поза спайком

- Збірка release (R8) не перевірялась — це задача 1.4.9.
- Запуск на пристрої/емуляторі: у середовищі спайку немає ні емулятора, ні підключеного пристрою (`adb devices` порожній).

## Знайдено пізніше, у каркасі 1.1.9

- **Інкрементальний KSP 2.3.15 нестабільний.** Після зміни classpath (наприклад, оновлення lock-файлів) `kspDebugKotlin` падає з `IllegalStateException: Number of loaded files in snapshots differs` (`ClasspathSnapshot.diff` у `KspAATask`) і падає далі на кожному перезапуску. `ksp.incremental.intermodule=false` не допомагає, тому в `gradle.properties` стоїть `ksp.incremental=false`: модулі малі, повна обробка KSP дешева. Перевірити знову при оновленні KSP.
- **Dependency locking і Android Lint.** Lint створює копії classpath `*ForLint` ліниво, лише коли lint-задача є в графі, тому `resolveAndLockAll` не може записати для них стан, а потім збірка з `lint` падає з `Resolved … which is not part of the dependency lock state`. Для цих конфігурацій блокування вимкнено (`DependencyLocking.kt` у `build-logic`): вони копіюють уже заблоковані classpath і нових залежностей не додають. Граф для lock-файлів будується через `incoming.resolutionResult`, а не `resolve()`: деякі конфігурації AGP (наприклад, `debugAndroidTestCompileClasspath`) не резолвляться напряму до артефактів.
- **Deprecated API у Compose BOM 2026.12.00:** `ListItem` із `headlineContent` (тепер заголовок — останній лямбда-параметр `content`) і `createComposeRule` з `junit4` (беремо `junit4.v2`, там `StandardTestDispatcher`).
- **Release-збірка з R8** (`./gradlew :app:assembleRelease`) збирається, APK без підпису ≈ 3,3 МБ. На пристрої не запускалась.
