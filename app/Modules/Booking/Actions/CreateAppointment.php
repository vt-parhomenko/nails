<?php

namespace App\Modules\Booking\Actions;

use App\Modules\Booking\Data\CreatedAppointment;
use App\Modules\Booking\Data\NewAppointment;
use App\Modules\Booking\Data\SlotOption;
use App\Modules\Booking\Enums\AppointmentStatus;
use App\Modules\Booking\Exceptions\SlotUnavailable;
use App\Modules\Booking\Support\ManageCode;
use App\Modules\Scheduling\Contracts\Availability;
use App\Modules\Scheduling\Contracts\BookingRules;
use App\Modules\Scheduling\Data\AvailabilityQuery;
use App\Modules\Scheduling\Data\DaySlots;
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
 * Створення запису із захистом від подвійного бронювання (арх. 6.5, кроки 4–8), v0 — клієнтський запис (CLIENT).
 *
 * 1. Lock-и в єдиному порядку (TenantLocks::forBooking): спільний rules → спільний schedule майстра → ексклюзивний
 *    майстер-день. Паралельні записи на того самого майстра й дату серіалізуються тут, до перевірок.
 * 2. Повторна перевірка під lock: обраний момент має бути серед вікон того самого рушія (Availability), що
 *    показує вікна сторінці; рахується з БД без кешу. Немає — SlotUnavailable з альтернативами.
 * 3. INSERT appointments + appointment_items у SAVEPOINT: якщо EXCLUDE все ж відхилив перетин (23P01) чи стався
 *    дедлок (40P01), відкат до точки збереження й SlotUnavailable (409, не 500). Транзакція лишається робочою,
 *    тож альтернативи рахуються в ній самій.
 * 4. Статус за правилами: auto → confirmed, manual → pending (pending теж займає слот).
 * 5. appointment_events (created), action_log (appointment.create), calendar_version++ — у тій самій транзакції.
 *
 * Працює на з'єднанні й у транзакції тенанта викликача (tenant.slug / TenantDb::run). Outbox клієнту (етап 2),
 * доменна подія AppointmentBooked (push майстру, Mercure) і запис майстром (STAFF, outside_hours) — задачі 1.2.5,
 * 1.2.11 і етап 2. «Будь-який майстер» (кілька кандидатів у циклі з SAVEPOINT) — задача 1.2.4.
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
        $now = CarbonImmutable::now();

        $this->locks->forBooking($db, [$data->staffId], [$date]);

        $day = $this->availability->slots($this->query($data, $date, $date, $now))[0] ?? null;

        if ($day === null || ! self::offers($day, $start)) {
            throw new SlotUnavailable($this->alternatives($data, $start, $timezone, $now));
        }

        $spec = $day->spec;
        $endsAt = $start->addMinutes($spec->durationMin);
        $status = $this->rules->confirmationMode($date) === ConfirmationMode::Auto
            ? AppointmentStatus::Confirmed
            : AppointmentStatus::Pending;
        $id = (string) Str::uuid7();
        $publicId = (string) Str::uuid();
        $manageCode = ManageCode::generate();

        $db->statement('savepoint create_appointment');

        try {
            $db->table('appointments')->insert([
                'id' => $id,
                'tenant_id' => $tenantId,
                'public_id' => $publicId,
                'manage_code_hash' => ManageCode::hash($manageCode),
                'manage_code_expires_at' => self::moment($endsAt->addDays(ManageCode::VALID_DAYS_AFTER_VISIT)),
                'staff_id' => $data->staffId,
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

            $db->table('appointment_items')->insert([
                'id' => (string) Str::uuid7(),
                'tenant_id' => $tenantId,
                'appointment_id' => $id,
                'service_id' => $data->service->id,
                'kind' => $data->service->kind->value,
                'name_snapshot' => $data->service->name,
                'duration_min' => $spec->durationMin,
                'price_amount' => $spec->priceAmount,
                'position' => 0,
            ]);

            $db->statement('release savepoint create_appointment');
        } catch (QueryException $e) {
            if (! in_array((string) $e->getCode(), ['23P01', '40P01'], true)) {
                throw $e;
            }

            $db->statement('rollback to savepoint create_appointment');

            throw new SlotUnavailable($this->alternatives($data, $start, $timezone, $now));
        }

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
                'staff_id' => $data->staffId,
                'client_id' => $data->clientId,
                'service_id' => $data->service->id,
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
     * Найближчі за часом вільні вікна того самого майстра й послуги: від обраної дати на ALTERNATIVES_SEARCH_DAYS днів
     * (рушій сам обріже до горизонту й мінімального часу), ближчі до обраного моменту першими, у відповіді — за часом.
     *
     * @return list<SlotOption>
     */
    private function alternatives(NewAppointment $data, CarbonImmutable $start, string $timezone, CarbonImmutable $now): array
    {
        $from = $start->setTimezone($timezone);
        $days = $this->availability->slots($this->query(
            $data,
            $from->toDateString(),
            $from->addDays(self::ALTERNATIVES_SEARCH_DAYS - 1)->toDateString(),
            $now,
        ));

        $candidates = [];

        foreach ($days as $day) {
            foreach ($day->starts as $candidate) {
                if ($candidate->getTimestamp() !== $start->getTimestamp()) {
                    $candidates[] = new SlotOption($candidate, $candidate->addMinutes($day->spec->durationMin), $day->staffId);
                }
            }
        }

        $distance = static fn (SlotOption $o): int => abs($o->start->getTimestamp() - $start->getTimestamp());
        usort($candidates, static fn (SlotOption $a, SlotOption $b): int => [$distance($a), $a->start->getTimestamp()] <=> [$distance($b), $b->start->getTimestamp()]);
        $nearest = array_slice($candidates, 0, self::ALTERNATIVES);
        usort($nearest, static fn (SlotOption $a, SlotOption $b): int => $a->start->getTimestamp() <=> $b->start->getTimestamp());

        return $nearest;
    }

    private function query(NewAppointment $data, string $from, string $to, CarbonImmutable $now): AvailabilityQuery
    {
        return new AvailabilityQuery(
            staffId: $data->staffId,
            serviceId: $data->service->id,
            from: $from,
            to: $to,
            audience: Audience::Client,
            now: $now,
        );
    }

    private static function offers(DaySlots $day, CarbonImmutable $start): bool
    {
        foreach ($day->starts as $candidate) {
            if ($candidate->getTimestamp() === $start->getTimestamp()) {
                return true;
            }
        }

        return false;
    }

    /** Момент для запиту до БД: рядком зі зсувом, а не об'єктом Carbon (не залежить від поясу сесії). */
    private static function moment(CarbonImmutable $moment): string
    {
        return $moment->setTimezone('UTC')->format('Y-m-d H:i:sP');
    }
}
