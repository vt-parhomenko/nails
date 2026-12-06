<?php

namespace App\Modules\Booking\Actions;

use App\Modules\Booking\Data\CreatedAppointment;
use App\Modules\Booking\Data\NewAppointment;
use App\Modules\Booking\Data\SlotOption;
use App\Modules\Booking\Enums\AppointmentStatus;
use App\Modules\Booking\Exceptions\SlotUnavailable;
use App\Modules\Booking\Support\ManageCode;
use App\Modules\Catalog\Data\ServiceDetails;
use App\Modules\Scheduling\Contracts\Availability;
use App\Modules\Scheduling\Contracts\BookingRules;
use App\Modules\Scheduling\Data\AvailabilityQuery;
use App\Modules\Scheduling\Data\ServiceSpec;
use App\Modules\Scheduling\Enums\Audience;
use App\Modules\Scheduling\Enums\ConfirmationMode;
use App\Modules\Tenants\Actions\BumpCalendarVersion;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Platform\Audit\ActionLog;
use App\Platform\Tenancy\TenantLocks;
use Carbon\CarbonImmutable;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use LogicException;

/**
 * Створення запису із захистом від подвійного бронювання (арх. 6.5, кроки 4–8), поки — клієнтський запис (CLIENT).
 *
 * 1. Кандидати: вказаний майстер або для «будь-якого» — усі, хто може виконати вибір (Availability::candidates).
 * 2. Lock-и в єдиному порядку (TenantLocks::forBooking): спільний rules → для кожного кандидата за staff_id спільний
 *    schedule і ексклюзивний майстер-день. Паралельні записи на тих самих майстрів і дату серіалізуються тут, до
 *    перевірок. Lock-и — в окремій точці збереження: дедлок (40P01) на них дає 409, а не 500.
 * 3. Повторна перевірка під lock: обраний момент має бути серед вікон того самого рушія (Availability), що показує
 *    вікна сторінці, обмеженого захопленими кандидатами; рахується з БД без кешу, з ущільненням. Немає — 409.
 * 4. Цикл за майстрами вікна в порядку призначення (арх. 6.4: gap → навантаження → position): INSERT appointments +
 *    appointment_items у SAVEPOINT; EXCLUDE (23P01) чи дедлок (40P01) — відкат до точки збереження й наступний
 *    майстер. Ніхто не підійшов — SlotUnavailable з альтернативами. Транзакція лишається робочою, тож альтернативи
 *    рахуються в ній самій.
 * 5. Статус за правилами дати: auto → confirmed, manual → pending (pending теж займає слот).
 * 6. appointment_events (created), action_log (appointment.create), calendar_version++ — у тій самій транзакції.
 *
 * Працює на з'єднанні й у транзакції тенанта викликача (tenant.slug / TenantDb::run). Outbox клієнту (етап 2),
 * доменна подія AppointmentBooked (push майстру, Mercure) і запис майстром (STAFF, outside_hours) — задачі 1.2.5,
 * 1.2.11 і етап 2.
 */
#[Scoped]
final readonly class CreateAppointment
{
    /** Скільки альтернатив пропонувати на 409 (арх. 6.5, крок 6). */
    public const int ALTERNATIVES = 3;

    /** У скількох днях від обраної дати шукати альтернативи (у межах горизонту запису). */
    public const int ALTERNATIVES_SEARCH_DAYS = 14;

    public function __construct(
        private TenantLocks $locks,
        private Availability $availability,
        private BookingRules $rules,
        private TenantDirectory $tenants,
        private BumpCalendarVersion $calendarVersion,
    ) {}

    /**
     * @throws SlotUnavailable
     */
    public function handle(Connection $db, string $tenantId, NewAppointment $data): CreatedAppointment
    {
        $timezone = $this->tenants->timezone($tenantId) ?? throw new LogicException('The tenant is not visible.');
        $start = $data->start->setTimezone('UTC');
        $date = $start->setTimezone($timezone)->toDateString();
        $query = $this->query($data, $date, CarbonImmutable::now());

        $candidates = $data->staffId === null ? $this->availability->candidates($query) : [$data->staffId];

        if ($candidates === [] || ! $this->lock($db, $candidates, $date)) {
            throw new SlotUnavailable($this->alternatives($query, $start, $timezone));
        }

        $checked = $data->staffId === null ? $query->restrictedTo($candidates) : $query;
        $day = $this->availability->slots($checked)[0] ?? null;
        $slot = $day?->slotAt($start);

        if ($day === null || $slot === null) {
            throw new SlotUnavailable($this->alternatives($query, $start, $timezone));
        }

        $status = $this->rules->confirmationMode($date) === ConfirmationMode::Auto
            ? AppointmentStatus::Confirmed
            : AppointmentStatus::Pending;
        $created = null;

        foreach ($slot->staffIds() as $staffId) {
            $created = $this->insert($db, $tenantId, $data, $staffId, $day->specs[$staffId], $start, $status);

            if ($created !== null) {
                break;
            }
        }

        if ($created === null) {
            throw new SlotUnavailable($this->alternatives($query, $start, $timezone));
        }

        [$id, $publicId, $manageCode, $staffId, $spec] = $created;
        $endsAt = $start->addMinutes($spec->durationMin);

        $db->table('appointment_events')->insert([
            'id' => (string) Str::uuid7(),
            'tenant_id' => $tenantId,
            'appointment_id' => $id,
            'event' => 'created',
            'actor_type' => $data->actor->value,
            'actor_id' => $data->actorId,
            'data' => json_encode(['status' => $status->value, 'source' => $data->source->value], JSON_THROW_ON_ERROR),
            'created_at' => $db->raw('now()'),
        ]);

        ActionLog::record(
            $db,
            $tenantId,
            $data->actor,
            $data->actorId,
            entityType: 'appointment',
            entityId: $id,
            operation: 'appointment.create',
            after: [
                'status' => $status->value,
                'source' => $data->source->value,
                'staff_id' => $staffId,
                'client_id' => $data->clientId,
                'service_id' => $data->serviceId,
                'addon_ids' => array_map(static fn (ServiceDetails $s): string => $s->id, array_slice($spec->services, 1)),
                'starts_at' => $start->toIso8601String(),
                'ends_at' => $endsAt->toIso8601String(),
                'buffer_before_min' => $spec->bufferBeforeMin,
                'buffer_after_min' => $spec->bufferAfterMin,
                'total_price_amount' => $spec->priceAmount,
            ],
            versionAfter: 1,
        );

        $calendarVersion = $this->calendarVersion->handle($db, $tenantId);

        return new CreatedAppointment(
            id: $id,
            publicId: $publicId,
            staffId: $staffId,
            services: $spec->services,
            status: $status,
            startsAt: $start,
            endsAt: $endsAt,
            durationMin: $spec->durationMin,
            priceAmount: $spec->priceAmount,
            manageCode: $manageCode,
            calendarVersion: $calendarVersion,
        );
    }

    /**
     * Lock-и запису (арх. 6.5, крок 4) у власній точці збереження: дедлок (40P01) відкочує лише її, транзакція
     * лишається робочою для альтернатив, а клієнт отримує 409. Порядок ключів однаковий для всіх транзакцій, тож
     * між записами дедлоку не буває; точка збереження — запобіжник від невідомих сценаріїв.
     *
     * @param  list<string>  $staffIds
     */
    private function lock(Connection $db, array $staffIds, string $date): bool
    {
        $db->statement('savepoint booking_locks');

        try {
            $this->locks->forBooking($db, $staffIds, [$date]);
        } catch (QueryException $e) {
            if ((string) $e->getCode() !== '40P01') {
                throw $e;
            }

            $db->statement('rollback to savepoint booking_locks');

            return false;
        }

        $db->statement('release savepoint booking_locks');

        return true;
    }

    /**
     * INSERT запису й позицій для одного майстра в точці збереження. null — EXCLUDE відхилив перетин (23P01) чи
     * стався дедлок (40P01): точку відкочено, можна пробувати наступного майстра.
     *
     * @return array{string, string, string, string, ServiceSpec}|null [id, public_id, код керування, майстер, serviceSpec]
     */
    private function insert(Connection $db, string $tenantId, NewAppointment $data, string $staffId, ServiceSpec $spec, CarbonImmutable $start, AppointmentStatus $status): ?array
    {
        $id = (string) Str::uuid7();
        $publicId = (string) Str::uuid();
        $manageCode = ManageCode::generate();
        $endsAt = $start->addMinutes($spec->durationMin);

        $db->statement('savepoint create_appointment');

        try {
            $db->table('appointments')->insert([
                'id' => $id,
                'tenant_id' => $tenantId,
                'public_id' => $publicId,
                'manage_code_hash' => ManageCode::hash($manageCode),
                'manage_code_expires_at' => self::moment($endsAt->addDays(ManageCode::VALID_DAYS_AFTER_VISIT)),
                'staff_id' => $staffId,
                'client_id' => $data->clientId,
                'status' => $status->value,
                'source' => $data->source->value,
                'referral_src' => $data->referral?->value,
                'starts_at' => self::moment($start),
                'ends_at' => self::moment($endsAt),
                'buffer_before_min' => $spec->bufferBeforeMin,
                'buffer_after_min' => $spec->bufferAfterMin,
                'total_duration_min' => $spec->durationMin,
                'total_price_amount' => $spec->priceAmount,
                'client_name_snapshot' => $data->clientName,
                'client_phone_snapshot' => $data->clientPhoneE164,
                'created_by_type' => $data->actor->value,
                'confirmed_at' => $status === AppointmentStatus::Confirmed ? $db->raw('now()') : null,
                'created_at' => $db->raw('now()'),
                'updated_at' => $db->raw('now()'),
            ]);

            // Позиції: основна послуга чи комбо (одна позиція з власними ціною й тривалістю), далі додаткові.
            $db->table('appointment_items')->insert(array_map(static fn (ServiceDetails $service, int $position): array => [
                'id' => (string) Str::uuid7(),
                'tenant_id' => $tenantId,
                'appointment_id' => $id,
                'service_id' => $service->id,
                'kind' => $service->kind->value,
                'name_snapshot' => $service->name,
                'duration_min' => $service->durationMin,
                'price_amount' => $service->priceAmount,
                'position' => $position,
            ], $spec->services, array_keys($spec->services)));

            $db->statement('release savepoint create_appointment');
        } catch (QueryException $e) {
            if (! in_array((string) $e->getCode(), ['23P01', '40P01'], true)) {
                throw $e;
            }

            $db->statement('rollback to savepoint create_appointment');

            return null;
        }

        return [$id, $publicId, $manageCode, $staffId, $spec];
    }

    /**
     * Найближчі за часом вільні вікна того самого вибору й майстра (для «будь-якого» — будь-якого з майстрів): від
     * обраної дати на ALTERNATIVES_SEARCH_DAYS днів (рушій сам обріже до горизонту, мінімального часу й ущільнення),
     * ближчі до обраного моменту першими, у відповіді — за часом.
     *
     * @return list<SlotOption>
     */
    private function alternatives(AvailabilityQuery $query, CarbonImmutable $start, string $timezone): array
    {
        $from = $start->setTimezone($timezone);
        $days = $this->availability->slots($query->forDates(
            $from->toDateString(),
            $from->addDays(self::ALTERNATIVES_SEARCH_DAYS - 1)->toDateString(),
        ));

        $candidates = [];

        foreach ($days as $day) {
            foreach ($day->slots as $slot) {
                if ($slot->start->getTimestamp() !== $start->getTimestamp()) {
                    $candidates[] = new SlotOption($slot->start, $day->endOf($slot), $slot->staffId());
                }
            }
        }

        $distance = static fn (SlotOption $o): int => abs($o->start->getTimestamp() - $start->getTimestamp());
        usort($candidates, static fn (SlotOption $a, SlotOption $b): int => [$distance($a), $a->start->getTimestamp()] <=> [$distance($b), $b->start->getTimestamp()]);
        $nearest = array_slice($candidates, 0, self::ALTERNATIVES);
        usort($nearest, static fn (SlotOption $a, SlotOption $b): int => $a->start->getTimestamp() <=> $b->start->getTimestamp());

        return $nearest;
    }

    private function query(NewAppointment $data, string $date, CarbonImmutable $now): AvailabilityQuery
    {
        return new AvailabilityQuery(
            staffId: $data->staffId,
            serviceId: $data->serviceId,
            from: $date,
            to: $date,
            audience: Audience::Client,
            now: $now,
            addonIds: $data->addonIds,
        );
    }

    /** Момент для запиту до БД: рядком зі зсувом, а не об'єктом Carbon (не залежить від поясу сесії). */
    private static function moment(CarbonImmutable $moment): string
    {
        return $moment->setTimezone('UTC')->format('Y-m-d H:i:sP');
    }
}
