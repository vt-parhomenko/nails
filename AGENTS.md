# Нотатки для агентів і розробників

- Мова: коментарі, документація й тексти інтерфейсу — українською; код, ідентифікатори й повідомлення комітів — англійською.
- PHP, Composer і Node локально не встановлені й не потрібні: усі команди виконуються в контейнерах (див. README.md).
  Не встановлюй PHP на хост і не додавай laravel/boost.
- Перед змінами читай відповідні розділи архітектури (`../docs/architecture.md`) і задачу плану (`../docs/implementation-plan.md`).
- Версії лише точні: Composer і npm без діапазонів, образи за digest, дії CI за SHA.
- Тенантні дані — лише через `App\Platform\Tenancy\TenantDb` (або middleware `tenant.*` і `TenantJob`); рантайм працює під `nails_app`
  з RLS. Нова таблиця — макросами `tenantId()`/`tenantForeign()`/`tenantRls()` і має пройти `RlsCatalogTest` (арх. 5.4, 5.7).
- Feature-тести не використовують `RefreshDatabase`/`DatabaseTransactions`: стан БД дає `Tests\Support\RefreshTestDatabase`.
- Перед комітом: `composer lint`, `composer analyse`, Pest (Unit, Feature, Arch) — у CI-образі або в dev-контейнері `app`.
- Повідомлення комітів — лише опис зміни, без трейлерів і підписів.
