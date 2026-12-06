<?php

namespace App\Modules\Ops\Support;

use App\Modules\Catalog\Actions\CreateService;
use App\Modules\Catalog\Actions\SetStaffServices;
use App\Modules\Catalog\Contracts\ServiceDirectory;
use App\Modules\Catalog\Data\NewService;
use App\Modules\Catalog\Data\StaffServiceOverride;
use App\Modules\Catalog\Enums\ServiceKind;
use App\Modules\Clients\Actions\BlockClient;
use App\Modules\Clients\Actions\FindOrCreateClientByPhone;
use App\Modules\Identity\Enums\MembershipRole;
use App\Modules\Scheduling\Actions\CreateDefaultBookingRules;
use App\Modules\Scheduling\Actions\CreateStubWeeklyTemplate;
use App\Modules\Scheduling\Actions\UpdateBookingRules;
use App\Modules\Tenants\Actions\AddStaffMember;
use App\Modules\Tenants\Actions\UpdateTenantProfile;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Modules\Tenants\Data\TenantProfileChanges;
use App\Platform\Audit\ActorKind;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use LogicException;

/**
 * Демо-студія (demo:seed --studio; задача 1.3.2): кабінет, на якому сторінка запису показує все, що вміє студія, —
 * для E2E Playwright (tests/e2e/studio.spec.ts) і ручної перевірки в dev.
 *
 * - Два майстри з однаковим графіком пн–пт 09:00–18:00: власниця OWNER_NAME і MASTER_NAME. У майстрині манікюр
 *   дорожчий (MASTER_MANICURE_PRICE), тож у «будь-якого вільного» картка показує «від …», і педикюр вона не робить —
 *   отже, і комбо «манікюр + педикюр» лише у власниці.
 * - Комбо дешевше за суму складових (бейдж знижки), до манікюру й комбо — додаткові послуги.
 * - «Будь-який вільний майстер» увімкнено (allow_any_staff), публічні контакти заповнено.
 * - Клієнт BLOCKED_CLIENT_PHONE — у чорному списку: запис з цим номером дає 422 contact_master.
 *
 * Послуги створює services() у транзакції pgsql_ops разом із тенантом (як у demo:seed), решту — completeStudio() під
 * nails_app (RLS) в одній транзакції тенанта одразу після створення. На наявний тенант повторно не накладається:
 * ручні зміни в dev лишаються.
 */
final readonly class DemoStudio
{
    public const string OWNER_NAME = 'Олена';

    public const string MASTER_NAME = 'Марія';

    /** Телефон майстрині (нереальний номер, вхід — auth:login-code). */
    public const string MASTER_PHONE = '+380670000098';

    /** Ціна манікюру з гель-лаком у майстрині, копійки (у послузі — 650 ₴). */
    public const int MASTER_MANICURE_PRICE = 70000;

    public const string BLOCKED_CLIENT_NAME = 'Заблокована Демо';

    /** Клієнт у чорному списку (нереальний номер; той самий — у tests/e2e/env.ts). */
    public const string BLOCKED_CLIENT_PHONE = '+380670000099';

    public const string INSTAGRAM = 'demo.studio';

    /**
     * Послуги студії в порядку створення: додаткові раніше за послуги, до яких їх прив'язано. Ключі — для зв'язків
     * (addons, items); ціна — копійки; position — порядок на сторінці.
     *
     * @var array<string, array{name: string, catalog: ?string, kind: ServiceKind, duration: int, price: int, position: int, addons?: list<string>, items?: list<string>}>
     */
    public const array SERVICES = [
        'french' => ['name' => 'Френч', 'catalog' => 'design_french', 'kind' => ServiceKind::Addon, 'duration' => 20, 'price' => 15000, 'position' => 10],
        'removal' => ['name' => 'Зняття покриття', 'catalog' => 'hand_coating_removal', 'kind' => ServiceKind::Addon, 'duration' => 15, 'price' => 10000, 'position' => 11],
        'manicure' => ['name' => 'Манікюр із покриттям гель-лаком', 'catalog' => 'manicure_with_gel_polish', 'kind' => ServiceKind::Main, 'duration' => 90, 'price' => 65000, 'position' => 1, 'addons' => ['french', 'removal']],
        'pedicure' => ['name' => 'Педикюр із покриттям гель-лаком', 'catalog' => 'pedicure_with_gel_polish', 'kind' => ServiceKind::Main, 'duration' => 120, 'price' => 85000, 'position' => 2],
        'combo' => ['name' => 'Манікюр + педикюр', 'catalog' => null, 'kind' => ServiceKind::Combo, 'duration' => 210, 'price' => 135000, 'position' => 3, 'items' => ['manicure', 'pedicure'], 'addons' => ['french']],
    ];

    public function __construct(
        private TenantDb $tenantDb,
        private TenantDirectory $tenants,
        private ServiceDirectory $services,
        private AddStaffMember $addStaff,
        private CreateStubWeeklyTemplate $weeklyTemplate,
        private SetStaffServices $staffServices,
        private UpdateBookingRules $rules,
        private UpdateTenantProfile $profile,
        private FindOrCreateClientByPhone $clients,
        private BlockClient $block,
    ) {}

    /**
     * Послуги студії на з'єднанні й у транзакції викликача (pgsql_ops разом зі створенням тенанта).
     *
     * @return int скільки послуг створено
     */
    public static function createServices(Connection $db, string $tenantId, CreateService $create): int
    {
        /** @var array<string, string> $ids */
        $ids = [];
        // За посиланням: складові й додаткові створюються раніше за послугу, що на них посилається.
        $idOf = static function (string $key) use (&$ids): string {
            return $ids[$key] ?? throw new LogicException("The demo studio service [{$key}] is created later.");
        };

        foreach (self::SERVICES as $key => $service) {
            $ids[$key] = $create->handle($db, $tenantId, new NewService(
                name: $service['name'],
                durationMin: $service['duration'],
                priceAmount: $service['price'],
                kind: $service['kind'],
                catalogCode: $service['catalog'],
                position: $service['position'],
                comboItemIds: array_map($idOf, $service['items'] ?? []),
                addonIds: array_map($idOf, $service['addons'] ?? []),
            ), ActorKind::Ops, null);
        }

        return count($ids);
    }

    /**
     * Друга майстриня з графіком і своїми цінами, «будь-який вільний», контакти й клієнт у чорному списку — в одній
     * транзакції тенанта під nails_app.
     */
    public function completeStudio(string $tenantId, string $ownerPhoneE164): void
    {
        $this->tenantDb->run($tenantId, function (Connection $db) use ($tenantId, $ownerPhoneE164): void {
            $profile = $this->tenants->profile($tenantId) ?? throw new LogicException('The demo studio is not visible.');
            $master = $this->addStaff->handle($db, $tenantId, self::MASTER_PHONE, self::MASTER_NAME, MembershipRole::Master);
            $this->weeklyTemplate->handle($db, $tenantId, $master->staffId, CarbonImmutable::now($profile->timezone)->toDateString());

            $this->staffServices->handle($db, $tenantId, $master->staffId, [
                new StaffServiceOverride($this->serviceId('manicure'), priceAmount: self::MASTER_MANICURE_PRICE),
                new StaffServiceOverride($this->serviceId('pedicure'), isEnabled: false),
            ], ActorKind::Ops, null);

            $this->rules->handle($db, $tenantId, [
                'min_lead_minutes' => CreateDefaultBookingRules::MIN_LEAD_MINUTES,
                'horizon_days' => CreateDefaultBookingRules::HORIZON_DAYS,
                'slot_step_minutes' => CreateDefaultBookingRules::SLOT_STEP_MINUTES,
                'default_buffer_before_min' => CreateDefaultBookingRules::BUFFER_BEFORE_MIN,
                'default_buffer_after_min' => CreateDefaultBookingRules::BUFFER_AFTER_MIN,
                'compaction_enabled' => CreateDefaultBookingRules::COMPACTION_ENABLED,
                'compaction_slots' => CreateDefaultBookingRules::COMPACTION_SLOTS,
                'confirmation_mode' => CreateDefaultBookingRules::CONFIRMATION_MODE->value,
                'allow_any_staff' => true,
                'reminders_enabled' => CreateDefaultBookingRules::REMINDERS_ENABLED,
                'reminder_time' => CreateDefaultBookingRules::REMINDER_TIME,
            ], ActorKind::Ops, null);

            $this->profile->handle($db, $tenantId, $profile->version, new TenantProfileChanges(contacts: [
                'phone_public' => $ownerPhoneE164,
                'instagram_username' => self::INSTAGRAM,
            ]), ActorKind::Ops, null);

            $client = $this->clients->handle($db, $tenantId, self::BLOCKED_CLIENT_PHONE, self::BLOCKED_CLIENT_NAME);
            $this->block->handle($db, $tenantId, $client->id, null, ActorKind::Ops, null);
        });
    }

    private function serviceId(string $key): string
    {
        foreach ($this->services->bookableByClients() as $service) {
            if ($service->name === self::SERVICES[$key]['name']) {
                return $service->id;
            }
        }

        throw new LogicException("The demo studio service [{$key}] is missing.");
    }
}
