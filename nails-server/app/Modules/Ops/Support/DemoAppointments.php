<?php

namespace App\Modules\Ops\Support;

use App\Modules\Booking\Actions\CompleteAppointment;
use App\Modules\Booking\Actions\CreateStaffAppointment;
use App\Modules\Booking\Contracts\ClientAppointments;
use App\Modules\Booking\Contracts\StaffAppointments;
use App\Modules\Booking\Data\AppointmentActor;
use App\Modules\Booking\Data\StaffBooking;
use App\Modules\Booking\Exceptions\OutsideWorkingHours;
use App\Modules\Booking\Exceptions\SlotUnavailable;
use App\Modules\Catalog\Contracts\ServiceDirectory;
use App\Modules\Catalog\Data\ServiceDetails;
use App\Modules\Clients\Actions\FindOrCreateClientForStaff;
use App\Modules\Identity\Contracts\MemberDirectory;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Platform\Audit\ActorKind;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use LogicException;

/**
 * Демо-записи (demo:seed --appointments; ТЗ «Тестовий акаунт для локальної розробки», арх. 14.7): записи на найближчі
 * робочі дні першого активного майстра й минулі візити демо-клієнток, щоб «Сьогодні», «Тиждень», статистика й п'ять
 * фраз ТЗ на заглушці AI (resources/ai/stub-scenarios.json) мали дані.
 *
 * - Записи створює CreateStaffAppointment, як запис майстром із застосунку (робочий час, EXCLUDE, журнали,
 *   calendar_version++, подія AppointmentChanged), кожен у власній транзакції тенанта під nails_app (RLS). Актор — ops.
 * - Майбутні: DAYS найближчих днів від сьогодні (у поясі тенанта, у межах LOOKAHEAD_DAYS), де в майстра є чи можна
 *   створити майбутні записи. День, де майбутні записи вже є, не чіпається; день без них отримує записи TIMES (лише
 *   майбутній час; день без робочого часу — OutsideWorkingHours — і зайнятий час — SlotUnavailable — пропускаються).
 *   Тож повторний запуск того самого дня нічого не додає, а запуск через кілька днів (наступний up dev-стека)
 *   доповнює найближчі дні — і фраза «завтра … відміна» має запис на 12:00.
 * - Минулі візити (PAST_VISITS): клієнтка без жодного виконаного візиту отримує свої записи N днів тому
 *   (CreateStaffAppointment дозволяє до 31 дня назад), позначені виконаними (CompleteAppointment). Графік демо-майстра
 *   діє з дня створення тенанта, тож минулий візит — з підтвердженням «поза графіком», як майстер вносить візит, що вже
 *   був; зайнятий час — на день раніше (до трьох спроб). Так у get_client є останні послуги Олени, а find_clients
 *   «Надя, вона вже була» знаходить Надію.
 * - Клієнти — з телефонами: повторний запуск прив'язує записи до тих самих клієнтів, а не створює нових.
 */
final readonly class DemoAppointments
{
    public const int DAYS = 3;

    public const int LOOKAHEAD_DAYS = 14;

    /**
     * Час у поясі тенанта і позиція послуги серед послуг для клієнтів (bookableByClients, з 0): педикюр, манікюр із
     * гель-лаком (з буфером — до 13:45) і гігієнічний — вікно 13:45–17:00 лишається вільним для «запиши Лену на 15:00».
     *
     * @var list<array{string, int}>
     */
    public const array TIMES = [['09:30', 2], ['12:00', 0], ['17:00', 1]];

    /**
     * Демо-клієнти майбутніх записів: ім'я і телефон (нереальні номери; SMS і повідомлення в dev не надсилаються).
     *
     * @var list<array{string, string}>
     */
    public const array CLIENTS = [
        ['Олена Демо', '+380670000001'],
        ['Ірина Демо', '+380670000002'],
        ['Наталія Демо', '+380670000003'],
    ];

    /**
     * Минулі виконані візити: ім'я, телефон, скільки днів тому, час, позиція послуги. Надія — лише з минулим візитом
     * («запиши іншу клієнтку Надю, вона вже була»), тож майбутніх записів не має.
     *
     * @var list<array{string, string, int, string, int}>
     */
    public const array PAST_VISITS = [
        ['Олена Демо', '+380670000001', 21, '11:00', 0],
        ['Олена Демо', '+380670000001', 7, '11:00', 1],
        ['Ірина Демо', '+380670000002', 14, '15:00', 2],
        ['Надія Демо', '+380670000004', 10, '12:00', 1],
    ];

    private const int PAST_ATTEMPTS = 3;

    public function __construct(
        private TenantDb $tenantDb,
        private TenantDirectory $tenants,
        private ServiceDirectory $services,
        private StaffAppointments $appointments,
        private ClientAppointments $visits,
        private MemberDirectory $members,
        private FindOrCreateClientForStaff $clients,
        private CreateStaffAppointment $create,
        private CompleteAppointment $complete,
    ) {}

    /**
     * @return int скільки записів створено (майбутніх і минулих; 0 — дані вже є)
     */
    public function seed(string $tenantId, CarbonImmutable $now): int
    {
        /** @var array{string, string, list<ServiceDetails>} $context */
        $context = $this->tenantDb->run($tenantId, function () use ($tenantId): array {
            $timezone = $this->tenants->timezone($tenantId) ?? throw new LogicException('The demo tenant is not visible.');
            $staffId = ($this->tenants->activeStaff()[0] ?? throw new LogicException('The demo tenant has no active staff.'))->id;

            return [$timezone, $staffId, $this->services->bookableByClients()];
        });

        [$timezone, $staffId, $services] = $context;

        if ($services === []) {
            return 0;
        }

        return $this->seedPastVisits($tenantId, $timezone, $staffId, $services, $now)
            + $this->seedUpcoming($tenantId, $timezone, $staffId, $services, $now);
    }

    /**
     * @param  list<ServiceDetails>  $services
     */
    private function seedUpcoming(string $tenantId, string $timezone, string $staffId, array $services, CarbonImmutable $now): int
    {
        $created = 0;
        $days = 0;
        $today = $now->setTimezone($timezone)->startOfDay();

        for ($offset = 0; $offset < self::LOOKAHEAD_DAYS && $days < self::DAYS; $offset++) {
            $day = $today->addDays($offset);
            $date = $day->toDateString();
            $from = $day->greaterThan($now) ? $day : $now;
            $upcoming = $this->tenantDb->run($tenantId, fn (): array => $this->appointments->startingBetween([$staffId], $from, $day->addDay()));

            if ($upcoming !== []) {
                $days++;

                continue;
            }

            $createdOnDay = 0;

            foreach (self::TIMES as $slot => [$time, $position]) {
                $start = CarbonImmutable::parse("{$date} {$time}", $timezone);

                if ($start->lessThanOrEqualTo($now)) {
                    continue;
                }

                [$name, $phone] = self::CLIENTS[($offset + $slot) % count(self::CLIENTS)];

                if ($this->book($tenantId, $staffId, $services[$position % count($services)], $start, $name, $phone) !== null) {
                    $createdOnDay++;
                }
            }

            $created += $createdOnDay;
            $days += $createdOnDay > 0 ? 1 : 0;
        }

        return $created;
    }

    /**
     * @param  list<ServiceDetails>  $services
     */
    private function seedPastVisits(string $tenantId, string $timezone, string $staffId, array $services, CarbonImmutable $now): int
    {
        /** @var array<string, string> $clientIds телефон → id клієнтки, яка ще не мала виконаних візитів */
        $clientIds = $this->tenantDb->run($tenantId, function (Connection $db) use ($tenantId, $staffId, $now): array {
            $owner = $this->members->activeOwnerUserIds($tenantId)[0] ?? throw new LogicException('The demo tenant has no active owner.');
            $member = $this->members->active($tenantId, $owner) ?? throw new LogicException('The demo owner is not an active member.');
            $ids = [];

            foreach (self::PAST_VISITS as [$name, $phone]) {
                $ids[$phone] ??= $this->clients->handle($db, $tenantId, $name, $phone, $staffId)->id;
            }

            $digests = $this->visits->visitDigests($member, array_values($ids), $now);

            return array_filter($ids, static fn (string $id): bool => ($digests[$id] ?? null)?->lastVisitAt === null);
        });

        $created = 0;
        $today = $now->setTimezone($timezone)->startOfDay();

        foreach (self::PAST_VISITS as [, $phone, $daysAgo, $time, $position]) {
            $clientId = $clientIds[$phone] ?? null;

            for ($attempt = 0; $clientId !== null && $attempt < self::PAST_ATTEMPTS; $attempt++) {
                $start = CarbonImmutable::parse($today->subDays($daysAgo + $attempt)->toDateString().' '.$time, $timezone);
                $id = $this->book($tenantId, $staffId, $services[$position % count($services)], $start, clientId: $clientId, outsideHours: true);

                if ($id !== null) {
                    $this->tenantDb->run($tenantId, fn (Connection $db) => $this->complete->handle($db, $tenantId, $id, new AppointmentActor(ActorKind::Ops, null)));
                    $created++;

                    break;
                }
            }
        }

        return $created;
    }

    /**
     * Запис майстром; null — час поза графіком (без $outsideHours) чи зайнятий.
     */
    private function book(string $tenantId, string $staffId, ServiceDetails $service, CarbonImmutable $start, ?string $name = null, ?string $phone = null, ?string $clientId = null, bool $outsideHours = false): ?string
    {
        try {
            return $this->tenantDb->run($tenantId, fn (Connection $db): string => $this->create->handle($db, $tenantId, new StaffBooking(
                staffId: $staffId,
                serviceId: $service->id,
                addonIds: [],
                start: $start,
                clientId: $clientId,
                clientName: $clientId === null ? $name : null,
                clientPhoneE164: $clientId === null ? $phone : null,
                outsideHoursConfirmed: $outsideHours,
                notifyClient: false,
                staffNote: null,
            ), new AppointmentActor(ActorKind::Ops, null))->id);
        } catch (OutsideWorkingHours|SlotUnavailable) {
            return null;
        }
    }
}
