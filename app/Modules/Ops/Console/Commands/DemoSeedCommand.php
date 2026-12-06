<?php

namespace App\Modules\Ops\Console\Commands;

use App\Modules\Catalog\Actions\CreateService;
use App\Modules\Catalog\Data\NewService;
use App\Modules\Clients\Enums\ConsentDocumentKind;
use App\Modules\Ops\Console\OperatorCommand;
use App\Modules\Ops\Support\DemoAppointments;
use App\Modules\Ops\Support\LegalTexts;
use App\Modules\Ops\Support\TenantArgument;
use App\Modules\Tenants\Actions\CreateTenant;
use App\Modules\Tenants\Data\CreatedTenant;
use App\Modules\Tenants\Data\NewTenant;
use App\Modules\Tenants\Enums\TenantMode;
use App\Modules\Tenants\Exceptions\TenantAlreadyExists;
use App\Modules\Tenants\Support\TenantSlug;
use App\Platform\Audit\ActorKind;
use App\Platform\Support\PhoneNumber;
use App\Platform\Tenancy\OpsDb;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;

/**
 * demo:seed — сідер демо-тенанта для staging і dev (задача 1.1.4): однією командою на чистій БД з'являється
 * тенант, на сторінку якого можна записатися.
 *
 * 1. catalog:seed, names:seed і consent:publish останньої версії згоди — вкладеними викликами (кожен — свій рядок
 *    журналу).
 * 2. Тенант як у tenant:create (власник, staff, правила, шаблон пн–пт 09:00–18:00) і демо-послуги — в одній
 *    транзакції pgsql_ops, тож або є все, або нічого.
 * 3. З --appointments — записи на найближчі робочі дні (DemoAppointments, під nails_app), і для вже наявного тенанта:
 *    так dev-стек (сервіс setup у compose.dev.yaml) щоразу має демо-кабінет із записами (ТЗ «Тестовий акаунт для
 *    локальної розробки», арх. 14.7).
 *
 * Повторний запуск нічого не дублює. У production не працює.
 *
 *   docker compose run --rm ops demo:seed --owner-phone=+380671234567 [--appointments]
 */
final class DemoSeedCommand extends OperatorCommand
{
    /**
     * Демо-послуги: з довідника й одна кастомна. Ціна — у копійках.
     *
     * @var list<array{name: string, catalog: ?string, duration: int, price: int, buffer_after: ?int}>
     */
    public const array SERVICES = [
        ['name' => 'Манікюр із покриттям гель-лаком', 'catalog' => 'manicure_with_gel_polish', 'duration' => 90, 'price' => 65000, 'buffer_after' => 15],
        ['name' => 'Манікюр гігієнічний', 'catalog' => 'manicure_hygienic', 'duration' => 60, 'price' => 40000, 'buffer_after' => null],
        ['name' => 'Педикюр із покриттям гель-лаком', 'catalog' => 'pedicure_with_gel_polish', 'duration' => 120, 'price' => 85000, 'buffer_after' => null],
        ['name' => 'Експрес-манікюр', 'catalog' => null, 'duration' => 45, 'price' => 30000, 'buffer_after' => null],
    ];

    protected $signature = 'demo:seed
        {--owner-phone= : Телефон власника демо-тенанта (вхід через auth:login-code)}
        {--slug=demo : Адреса демо-сторінки}
        {--name=Демо-майстер : Назва демо-тенанта}
        {--appointments : Додати записи на найближчі робочі дні, якщо майбутніх записів немає}';

    protected $description = 'Створити демо-тенант для staging: довідник, згода, тенант, розклад і послуги';

    protected array $maskedPhoneInputs = ['owner-phone'];

    public function handle(OpsDb $opsDb, CreateTenant $createTenant, CreateService $createService, TenantArgument $tenants, DemoAppointments $appointments): int
    {
        if ($this->laravel->isProduction()) {
            $this->components->error(__('ops.demo_seed.production_forbidden'));

            return self::FAILURE;
        }

        $slug = (string) $this->option('slug');
        $name = trim((string) $this->option('name'));
        $phone = PhoneNumber::normalizeUaMobile((string) $this->option('owner-phone'));

        if ($phone === null) {
            $this->components->error(__('ops.tenant_create.invalid_phone'));

            return self::FAILURE;
        }

        if (! TenantSlug::isValid($slug)) {
            $this->components->error(__('ops.tenant_create.invalid_slug', ['slug' => $slug]));

            return self::FAILURE;
        }

        if ($name === '' || mb_strlen($name) > 100) {
            $this->components->error(__('ops.tenant_create.invalid_name'));

            return self::FAILURE;
        }

        if ($this->call('catalog:seed') !== self::SUCCESS || $this->call('names:seed') !== self::SUCCESS) {
            return self::FAILURE;
        }

        $consentVersion = LegalTexts::latestVersion(ConsentDocumentKind::PdConsent->value, 'uk');

        if ($consentVersion === null || $this->call('consent:publish', [
            'version' => $consentVersion,
            '--kind' => ConsentDocumentKind::PdConsent->value,
            '--locale' => 'uk',
        ]) !== self::SUCCESS) {
            return self::FAILURE;
        }

        $data = new NewTenant(name: $name, slug: $slug, mode: TenantMode::Solo, timezone: 'Europe/Kyiv', ownerPhoneE164: $phone);

        try {
            /** @var CreatedTenant $created */
            $created = $opsDb->run(function (Connection $db) use ($createTenant, $createService, $data): CreatedTenant {
                $created = $createTenant->handle($db, $data);

                foreach (self::SERVICES as $position => $service) {
                    $createService->handle($db, $created->tenantId, new NewService(
                        name: $service['name'],
                        durationMin: $service['duration'],
                        priceAmount: $service['price'],
                        catalogCode: $service['catalog'],
                        bufferAfterMin: $service['buffer_after'],
                        position: $position + 1,
                    ), ActorKind::Ops, null);
                }

                return $created;
            });
        } catch (TenantAlreadyExists) {
            $this->components->info(__('ops.demo_seed.exists', ['slug' => $slug]));

            return $this->seedAppointments($tenants->resolve($slug), $appointments);
        }

        $this->components->info(__('ops.demo_seed.created', ['slug' => $slug, 'services' => count(self::SERVICES)]));
        $this->components->twoColumnDetail('tenant_id', $created->tenantId);
        $this->components->twoColumnDetail('staff_id', $created->staffId);
        $this->line(__('ops.tenant_create.next_steps', [
            'url' => config()->string('app.public_url').'/'.$slug.'/book',
            'phone' => $phone,
        ]));

        return $this->seedAppointments($created->tenantId, $appointments);
    }

    /**
     * --appointments: записи на найближчі робочі дні, якщо в демо-майстра немає майбутніх. Тенант з тим самим slug,
     * але призупинений, slug не знаходить — тоді записи не додаються.
     */
    private function seedAppointments(?string $tenantId, DemoAppointments $appointments): int
    {
        if (! $this->option('appointments')) {
            return self::SUCCESS;
        }

        if ($tenantId === null) {
            $this->components->error(__('ops.tenant_not_found', ['tenant' => $this->option('slug')]));

            return self::FAILURE;
        }

        $created = $appointments->seed($tenantId, CarbonImmutable::now());

        $this->components->info($created > 0
            ? __('ops.demo_seed.appointments_created', ['count' => $created])
            : __('ops.demo_seed.appointments_kept'));

        return self::SUCCESS;
    }
}
