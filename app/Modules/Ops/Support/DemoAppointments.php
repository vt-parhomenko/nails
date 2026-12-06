<?php

namespace App\Modules\Ops\Support;

use App\Modules\Booking\Actions\CreateStaffAppointment;
use App\Modules\Booking\Contracts\StaffAppointments;
use App\Modules\Booking\Data\AppointmentActor;
use App\Modules\Booking\Data\StaffBooking;
use App\Modules\Booking\Exceptions\OutsideWorkingHours;
use App\Modules\Booking\Exceptions\SlotUnavailable;
use App\Modules\Catalog\Contracts\ServiceDirectory;
use App\Modules\Catalog\Data\ServiceDetails;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Platform\Audit\ActorKind;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use LogicException;

/**
 * Демо-записи (demo:seed --appointments; ТЗ «Тестовий акаунт для локальної розробки», арх. 14.7): записи на найближчі
 * робочі дні першого активного майстра, щоб «Сьогодні», «Тиждень» і статистика демо-кабінету не були порожні.
 *
 * - Записи створює CreateStaffAppointment, як запис майстром із застосунку (робочий час, EXCLUDE, журнали,
 *   calendar_version++, подія AppointmentChanged), кожен у власній транзакції тенанта під nails_app (RLS). Актор — ops.
 * - Дні — від сьогодні в поясі тенанта, лише майбутній час. День без робочого часу на цей час (OutsideWorkingHours)
 *   пропускається, зайнятий час (SlotUnavailable) — теж; DAYS днів із записами в межах LOOKAHEAD_DAYS.
 * - Клієнти — CLIENTS з телефонами: повторний запуск прив'язує записи до тих самих клієнтів, а не створює нових.
 * - Поки в майстра є майбутні записи, нічого не додає; коли всі минули (dev-стек підняли через тиждень) — додає записи
 *   на нові найближчі дні.
 */
final readonly class DemoAppointments
{
    public const int DAYS = 3;

    public const int LOOKAHEAD_DAYS = 14;

    /**
     * Час у поясі тенанта і позиція послуги серед послуг для клієнтів (bookableByClients, з 0).
     *
     * @var list<array{string, int}>
     */
    public const array TIMES = [['10:00', 0], ['12:30', 1], ['15:00', 2]];

    /**
     * Демо-клієнти: ім'я і телефон (нереальні номери; SMS і повідомлення в dev не надсилаються).
     *
     * @var list<array{string, string}>
     */
    public const array CLIENTS = [
        ['Олена Демо', '+380670000001'],
        ['Ірина Демо', '+380670000002'],
        ['Наталія Демо', '+380670000003'],
    ];

    public function __construct(
        private TenantDb $tenantDb,
        private TenantDirectory $tenants,
        private ServiceDirectory $services,
        private StaffAppointments $appointments,
        private CreateStaffAppointment $create,
    ) {}

    /**
     * @return int скільки записів створено (0 — у майстра вже є майбутні записи)
     */
    public function seed(string $tenantId, CarbonImmutable $now): int
    {
        /** @var array{string, string, list<ServiceDetails>, bool} $context */
        $context = $this->tenantDb->run($tenantId, function () use ($tenantId, $now): array {
            $timezone = $this->tenants->timezone($tenantId) ?? throw new LogicException('The demo tenant is not visible.');
            $staffId = ($this->tenants->activeStaff()[0] ?? throw new LogicException('The demo tenant has no active staff.'))->id;
            $upcoming = $this->appointments->startingBetween([$staffId], $now, $now->addDays(self::LOOKAHEAD_DAYS + 1));

            return [$timezone, $staffId, $this->services->bookableByClients(), $upcoming !== []];
        });

        [$timezone, $staffId, $services, $hasUpcoming] = $context;

        if ($hasUpcoming || $services === []) {
            return 0;
        }

        $created = 0;
        $days = 0;
        $today = $now->setTimezone($timezone)->startOfDay();

        for ($offset = 0; $offset < self::LOOKAHEAD_DAYS && $days < self::DAYS; $offset++) {
            $date = $today->addDays($offset)->toDateString();
            $createdOnDay = 0;

            foreach (self::TIMES as $slot => [$time, $position]) {
                $start = CarbonImmutable::parse("{$date} {$time}", $timezone);

                if ($start->lessThanOrEqualTo($now)) {
                    continue;
                }

                [$name, $phone] = self::CLIENTS[($offset + $slot) % count(self::CLIENTS)];
                $service = $services[$position % count($services)];

                try {
                    $this->tenantDb->run($tenantId, fn (Connection $db) => $this->create->handle($db, $tenantId, new StaffBooking(
                        staffId: $staffId,
                        serviceId: $service->id,
                        addonIds: [],
                        start: $start,
                        clientId: null,
                        clientName: $name,
                        clientPhoneE164: $phone,
                        outsideHoursConfirmed: false,
                        notifyClient: false,
                        staffNote: null,
                    ), new AppointmentActor(ActorKind::Ops, null)));
                } catch (OutsideWorkingHours|SlotUnavailable) {
                    continue;
                }

                $createdOnDay++;
            }

            $created += $createdOnDay;
            $days += $createdOnDay > 0 ? 1 : 0;
        }

        return $created;
    }
}
