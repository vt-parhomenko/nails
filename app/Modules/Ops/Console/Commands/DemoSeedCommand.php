<?php

namespace App\Modules\Ops\Console\Commands;

use App\Modules\Billing\Actions\SetDefaultCreditAllowance;
use App\Modules\Catalog\Actions\CreateService;
use App\Modules\Catalog\Data\NewService;
use App\Modules\Clients\Enums\ConsentDocumentKind;
use App\Modules\Ops\Console\OperatorCommand;
use App\Modules\Ops\Support\DemoAppointments;
use App\Modules\Ops\Support\DemoStudio;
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
use App\Platform\Tenancy\TenantDb;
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
 * 3. З --appointments — записи на найближчі робочі дні й минулі візити демо-клієнток (DemoAppointments, під nails_app),
 *    і для вже наявного тенанта: так dev-стек (сервіс setup у compose.dev.yaml) щоразу має демо-кабінет із записами, а
 *    п'ять фраз ТЗ на заглушці AI — дані для карток (ТЗ «Тестовий акаунт для локальної розробки», арх. 14.7).
 *
 * 4. З --studio (задача 1.3.2) — демо-студія (Support/DemoStudio): два майстри з різними цінами, комбо зі знижкою,
 *    додаткові послуги, «будь-який вільний майстер» і клієнт у чорному списку. Послуги — в тій самій транзакції
 *    pgsql_ops, решта — одразу після неї в транзакції тенанта під nails_app. Для E2E студії (tests/e2e/studio.spec.ts).
 *
 * Типовий ліміт кредитів (задача 1.5.1) створює tenant:create; тенанту, створеному до 1.5.1, повторний запуск додає
 * його (під nails_app), наявний ліміт не змінює.
 *
 * Повторний запуск нічого не дублює. У production не працює.
 *
 *   docker compose run --rm ops demo:seed --owner-phone=+380671234567 [--appointments]
 *   docker compose run --rm ops demo:seed --studio --slug=demo-studio --name=Демо-студія --owner-phone=+380501234568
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
        {--appointments : Додати записи на найближчі робочі дні, де їх немає, і минулі візити демо-клієнток}
        {--studio : Демо-студія для E2E: два майстри з різними цінами, комбо, додаткові послуги, будь-який вільний майстер, клієнт у чорному списку}';

    protected $description = 'Створити демо-тенант для staging: довідник, згода, тенант, розклад і послуги';

    protected array $maskedPhoneInputs = ['owner-phone'];

    public function handle(OpsDb $opsDb, CreateTenant $createTenant, CreateService $createService, TenantArgument $tenants, DemoAppointments $appointments, DemoStudio $studio, TenantDb $tenantDb, SetDefaultCreditAllowance $credits): int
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

        $isStudio = (bool) $this->option('studio');
        $data = new NewTenant(
            name: $name,
            slug: $slug,
            mode: $isStudio ? TenantMode::Studio : TenantMode::Solo,
            timezone: 'Europe/Kyiv',
            ownerPhoneE164: $phone,
            ownerName: $isStudio ? DemoStudio::OWNER_NAME : null,
        );

        try {
            /** @var array{CreatedTenant, int} $result */
            $result = $opsDb->run(function (Connection $db) use ($createTenant, $createService, $data, $isStudio): array {
                $created = $createTenant->handle($db, $data);

                if ($isStudio) {
                    return [$created, DemoStudio::createServices($db, $created->tenantId, $createService)];
                }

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

                return [$created, count(self::SERVICES)];
            });
        } catch (TenantAlreadyExists) {
            $this->components->info(__('ops.demo_seed.exists', ['slug' => $slug]));
            $tenantId = $tenants->resolve($slug);

            if ($tenantId !== null && $tenantDb->run($tenantId, fn (Connection $db): bool => $credits->handle($db, $tenantId, 'demo:seed', CarbonImmutable::now()))) {
                $this->components->info(__('ops.demo_seed.credits_created'));
            }

            return $this->seedAppointments($tenantId, $appointments);
        }

        [$created, $services] = $result;

        if ($isStudio) {
            $studio->completeStudio($created->tenantId, $phone);
        }

        $this->components->info(__($isStudio ? 'ops.demo_seed.studio_created' : 'ops.demo_seed.created', ['slug' => $slug, 'services' => $services]));
        $this->components->twoColumnDetail('tenant_id', $created->tenantId);
        $this->components->twoColumnDetail('staff_id', $created->staffId);
        $this->line(__('ops.tenant_create.next_steps', [
            'url' => config()->string('app.public_url').'/'.$slug.'/book',
            'phone' => $phone,
        ]));

        return $this->seedAppointments($created->tenantId, $appointments);
    }

    /**
     * --appointments: записи на найближчі робочі дні, де їх ще немає, і минулі візити клієнток без жодного візиту
     * (DemoAppointments). Тенант з тим самим slug, але призупинений, slug не знаходить — тоді записи не додаються.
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
