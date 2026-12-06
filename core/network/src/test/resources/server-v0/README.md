# Фікстури відповідей сервера

`ServerContractV0Test` проганяє ці файли крізь увесь мережевий шар. Формат — `nails-server/openapi/openapi.json` і арх. 7.12–7.15.

| Файл | Звідки |
|---|---|
| `auth_token_201.json`, `auth_token_403_no_active_membership.json`, `auth_token_422_login_code_invalid.json`, `me_200.json`, `appointments_page1_200.json`, `appointments_page2_200.json` | Записано з dev-сервера 2026-12-06 (задача 1.1.8), токен замінено вигаданим того самого вигляду. Після HTTP-платформи (1.2.7) і профілю тенанта (1.2.12) форма цих відповідей не змінилась (звірено з ресурсами сервера й `openapi.json` 2026-12-07) |
| `calendar_200.json`, `calendar_422_validation_failed.json` | Побудовано 2026-12-07 з точних очікувань `nails-server/tests/Feature/Api/CalendarTest.php` (дні, інтервали, запис, помилка періоду), ідентифікатори — з фікстур вище. Dev-сервер тоді був зайнятий іншим воркером, тож не записувалось |
| `problem_412_version_mismatch.json`, `problem_428_precondition_required.json`, `problem_429_too_many_requests.json`, `problem_426_app_update_required.json` | Побудовано 2026-12-07 з `ProblemDetails::response()`, `resources/lang/uk/problems.php` і тестів `IfMatchTest`, `RateLimitsTest`, `ApiPlatformTest` сервера (задача 1.2.7) |

Якщо сервер змінить формат — перезаписати файли з dev-сервера й оновити цю таблицю.
