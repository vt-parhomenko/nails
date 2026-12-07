<?php

namespace App\Modules\Booking\Actions;

use App\Modules\Booking\Data\AppointmentActor;
use App\Modules\Booking\Data\CreatedAppointment;
use App\Modules\Booking\Data\NewAppointment;
use App\Modules\Booking\Enums\AppointmentEventType;
use App\Modules\Booking\Enums\AppointmentStatus;
use App\Modules\Booking\Exceptions\OutsideWorkingHours;
use App\Modules\Booking\Exceptions\SlotUnavailable;
use App\Modules\Booking\Exceptions\TimeNotOffered;
use App\Modules\Booking\Support\AppointmentRows;
use App\Modules\Booking\Support\AppointmentSideEffects;
use App\Modules\Booking\Support\ManageCode;
use App\Modules\Booking\Support\SlotAlternatives;
use App\Modules\Booking\Support\SlotRejection;
use App\Modules\Catalog\Data\ServiceDetails;
use App\Modules\Scheduling\Contracts\Availability;
use App\Modules\Scheduling\Contracts\BookingRules;
use App\Modules\Scheduling\Data\AvailabilityQuery;
use App\Modules\Scheduling\Data\ServiceSpec;
use App\Modules\Scheduling\Enums\Audience;
use App\Modules\Scheduling\Enums\ConfirmationMode;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Platform\Tenancy\TenantLocks;
use Carbon\CarbonImmutable;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Створення запису із захистом від подвійного бронювання (арх. 6.5, кроки 4–8).
 *
 * Клієнтський запис (CLIENT):
 * 1. Кандидати: вказаний майстер або для «будь-якого» — усі, хто може виконати вибір (Availability::candidates).
 * 2. Lock-и в єдиному порядку (TenantLocks::forBooking): спільний rules → для кожного кандидата за staff_id спільний
 *    schedule і ексклюзивний майстер-день. Паралельні записи на тих самих майстрів і дату серіалізуються тут, до
 *    перевірок. Lock-и — в окремій точці збереження: дедлок (40P01) на них дає 409, а не 500.
 * 3. Повторна перевірка під lock: обраний момент має бути серед вікон того самого рушія (Availability), що показує
 *    вікна сторінці, обмеженого захопленими кандидатами; рахується з БД без кешу, з ущільненням. Немає — 409:
 *    SlotUnavailable (slot_taken), якщо час перетинає чужий запис у кожного кандидата, інакше TimeNotOffered
 *    (slot_not_offered: час вільний, але клієнту не пропонується — ущільнення, мінімальний час тощо; SlotRejection).
 * 4. Цикл за майстрами вікна в порядку призначення (арх. 6.4: gap → навантаження → position): INSERT appointments +
 *    appointment_items у SAVEPOINT; EXCLUDE (23P01) чи дедлок (40P01) — відкат до точки збереження й наступний
 *    майстер. Ніхто не підійшов — SlotUnavailable з альтернативами. Транзакція лишається робочою, тож альтернативи
 *    рахуються в ній самій.
 * 5. Статус за правилами дати: auto → confirmed, manual → pending (pending теж займає слот).
 *
 * Запис майстром (STAFF, задача 1.2.5): майстер обов'язковий; мінімальний час, горизонт, ущільнення й сітка не діють —
 * час довільний (від STAFF_PAST_DAYS днів тому до STAFF_FUTURE_DAYS уперед). Під тими самими lock-ами: serviceSpec
 * майстра на дату, ядро запису — у робочому часі (Availability::withinWorkingHours), інакше лише з явним
 * outside_hours (OutsideWorkingHours → 422); перетин відсікає EXCLUDE (23P01 → 409 з альтернативами з усієї сітки
 * майстра). Статус — завжди confirmed (арх. 6.5, крок 7).
 *
 * Далі для обох: appointment_events (created), action_log (appointment.create), calendar_version++ і подія
 * AppointmentChanged — у тій самій транзакції (AppointmentSideEffects).
 *
 * Працює на з'єднанні й у транзакції тенанта викликача (tenant.slug / tenant.token / TenantDb::run). Outbox клієнту
 * (етап 2) і push майстру (1.4.6) — пізніше; «повідомити клієнта» поки лише зберігається в події created.
 */
#[Scoped]
final readonly class CreateAppointment
{
    /** Найдавніший момент запису майстром (днів тому): внести візит, що вже відбувся. */
    public const int STAFF_PAST_DAYS = 31;

    /** Найпізніша дата запису майстром (днів уперед), як і для змін розкладу (арх. 7.17). */
    public const int STAFF_FUTURE_DAYS = 730;

    public function __construct(
        private TenantLocks $locks,
        private Availability $availability,
        private BookingRules $rules,
        private TenantDirectory $tenants,
        private SlotAlternatives $alternatives,
        private SlotRejection $rejection,
        private AppointmentSideEffects $effects,
    ) {}

    /**
     * @throws SlotUnavailable
     * @throws TimeNotOffered
     * @throws OutsideWorkingHours
     * @throws ValidationException
     */
    public function handle(Connection $db, string $tenantId, NewAppointment $data): CreatedAppointment
    {
        $timezone = $this->tenants->timezone($tenantId) ?? throw new LogicException('The tenant is not visible.');
        $start = $data->start->setTimezone('UTC');
        $date = $start->setTimezone($timezone)->toDateString();
        $now = CarbonImmutable::now();
        $query = new AvailabilityQuery(
            staffId: $data->staffId,
            serviceId: $data->serviceId,
            from: $date,
            to: $date,
            audience: $data->audience,
            now: $now,
            addonIds: $data->addonIds,
        );

        [$created, $status, $outsideHours] = $data->audience === Audience::Staff
            ? $this->createForStaff($db, $tenantId, $data, $query, $start, $timezone)
            : $this->createForClient($db, $tenantId, $data, $query, $start, $timezone);

        [$id, $publicId, $manageCode, $staffId, $spec] = $created;
        $endsAt = $start->addMinutes($spec->durationMin);
        $eventData = ['status' => $status->value, 'source' => $data->source->value];

        if ($data->audience === Audience::Staff) {
            $eventData += ['notify_client' => $data->notifyClient, 'outside_hours' => $outsideHours];
        }

        $calendarVersion = (int) $this->effects->changed(
            $db,
            $tenantId,
            $id,
            AppointmentEventType::Created,
            'appointment.create',
            new AppointmentActor($data->actor, $data->actorId, $data->userId),
            $eventData,
            before: null,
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
                'outside_hours' => $outsideHours,
            ],
            versionAfter: 1,
            staffIds: [$staffId],
            dates: [$start->setTimezone($timezone)->toDateString()],
        );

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
     * @return array{array{string, string, string, string, ServiceSpec}, AppointmentStatus, bool}
     *
     * @throws SlotUnavailable
     * @throws TimeNotOffered
     */
    private function createForClient(Connection $db, string $tenantId, NewAppointment $data, AvailabilityQuery $query, CarbonImmutable $start, string $timezone): array
    {
        $date = $query->from;
        $candidates = $data->staffId === null ? $this->availability->candidates($query) : [$data->staffId];

        // Вибір більше ніхто не виконує (майстра чи послугу щойно вимкнули): час не пропонується.
        if ($candidates === []) {
            throw new TimeNotOffered($this->alternatives->nearest($query, $start, $timezone));
        }

        if (! $this->lock($db, $candidates, $date)) {
            throw new SlotUnavailable($this->alternatives->nearest($query, $start, $timezone));
        }

        $checked = $data->staffId === null ? $query->restrictedTo($candidates) : $query;
        $day = $this->availability->slots($checked)[0] ?? null;
        $slot = $day?->slotAt($start);

        if ($day === null || $slot === null) {
            // Дня немає (минуле, за горизонтом, немає правил) — час не пропонується; є — зайнято чи не пропонується.
            throw $this->rejection->forClient($query, $day->specs ?? [], $start, $timezone);
        }

        $status = $this->rules->confirmationMode($date) === ConfirmationMode::Auto
            ? AppointmentStatus::Confirmed
            : AppointmentStatus::Pending;

        foreach ($slot->staffIds() as $staffId) {
            $created = $this->insert($db, $tenantId, $data, $staffId, $day->specs[$staffId], $start, $status, outsideHours: false);

            if ($created !== null) {
                return [$created, $status, false];
            }
        }

        throw new SlotUnavailable($this->alternatives->nearest($query, $start, $timezone));
    }

    /**
     * @return array{array{string, string, string, string, ServiceSpec}, AppointmentStatus, bool}
     *
     * @throws SlotUnavailable
     * @throws OutsideWorkingHours
     * @throws ValidationException
     */
    private function createForStaff(Connection $db, string $tenantId, NewAppointment $data, AvailabilityQuery $query, CarbonImmutable $start, string $timezone): array
    {
        $staffId = $data->staffId ?? throw new LogicException('A staff booking needs a staff member.');
        self::assertStaffWindow($start, $query->now, $timezone);

        if (! $this->lock($db, [$staffId], $query->from)) {
            throw new SlotUnavailable($this->alternatives->nearest($query, $start, $timezone));
        }

        // Під lock-ами: послугу чи майстра могли щойно вимкнути — тоді вікон немає, як і для клієнта.
        $spec = $this->availability->serviceSpec($query)
            ?? throw new SlotUnavailable($this->alternatives->nearest($query, $start, $timezone));
        $withinHours = $this->availability->withinWorkingHours($staffId, $start, $spec->durationMin);

        if (! $withinHours && ! $data->outsideHoursConfirmed) {
            throw new OutsideWorkingHours;
        }

        $created = $this->insert($db, $tenantId, $data, $staffId, $spec, $start, AppointmentStatus::Confirmed, outsideHours: ! $withinHours)
            ?? throw new SlotUnavailable($this->alternatives->nearest($query, $start, $timezone));

        return [$created, AppointmentStatus::Confirmed, ! $withinHours];
    }

    /**
     * Запис майстром — від STAFF_PAST_DAYS днів тому (внести візит, що вже був) до STAFF_FUTURE_DAYS днів уперед.
     *
     * @throws ValidationException
     */
    public static function assertStaffWindow(CarbonImmutable $start, CarbonImmutable $now, string $timezone): void
    {
        $date = $start->setTimezone($timezone)->toDateString();
        $today = $now->setTimezone($timezone)->startOfDay();

        if ($start->lessThan($now->subDays(self::STAFF_PAST_DAYS)) || $date > $today->addDays(self::STAFF_FUTURE_DAYS)->toDateString()) {
            throw ValidationException::withMessages([
                'start' => __('appointments.start_out_of_range', ['past' => self::STAFF_PAST_DAYS, 'future' => self::STAFF_FUTURE_DAYS]),
            ]);
        }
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
    private function insert(Connection $db, string $tenantId, NewAppointment $data, string $staffId, ServiceSpec $spec, CarbonImmutable $start, AppointmentStatus $status, bool $outsideHours): ?array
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
                'manage_code_expires_at' => AppointmentRows::moment($endsAt->addDays(ManageCode::VALID_DAYS_AFTER_VISIT)),
                'staff_id' => $staffId,
                'client_id' => $data->clientId,
                'status' => $status->value,
                'source' => $data->source->value,
                'referral_src' => $data->referral?->value,
                'starts_at' => AppointmentRows::moment($start),
                'ends_at' => AppointmentRows::moment($endsAt),
                'buffer_before_min' => $spec->bufferBeforeMin,
                'buffer_after_min' => $spec->bufferAfterMin,
                'total_duration_min' => $spec->durationMin,
                'total_price_amount' => $spec->priceAmount,
                'client_name_snapshot' => $data->clientName,
                'client_phone_snapshot' => $data->clientPhoneE164,
                'staff_note' => $data->staffNote,
                'outside_hours' => $outsideHours,
                'created_by_type' => $data->actor->value,
                'created_by_user_id' => $data->userId,
                'confirmed_at' => $status === AppointmentStatus::Confirmed ? $db->raw('now()') : null,
                'created_at' => $db->raw('now()'),
                'updated_at' => $db->raw('now()'),
            ]);

            self::insertItems($db, $tenantId, $id, $spec);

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
     * Позиції запису: основна послуга чи комбо (одна позиція з власними ціною й тривалістю), далі додаткові — усе так,
     * як виконує майстер (ServiceSpec::$services).
     */
    public static function insertItems(Connection $db, string $tenantId, string $appointmentId, ServiceSpec $spec): void
    {
        $db->table('appointment_items')->insert(array_map(static fn (ServiceDetails $service, int $position): array => [
            'id' => (string) Str::uuid7(),
            'tenant_id' => $tenantId,
            'appointment_id' => $appointmentId,
            'service_id' => $service->id,
            'kind' => $service->kind->value,
            'name_snapshot' => $service->name,
            'duration_min' => $service->durationMin,
            'price_amount' => $service->priceAmount,
            'position' => $position,
        ], $spec->services, array_keys($spec->services)));
    }
}
