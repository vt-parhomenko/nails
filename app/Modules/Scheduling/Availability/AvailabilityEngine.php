<?php

namespace App\Modules\Scheduling\Availability;

use App\Modules\Booking\Contracts\StaffOccupancy;
use App\Modules\Catalog\Contracts\ServiceDirectory;
use App\Modules\Catalog\Data\ServiceDetails;
use App\Modules\Catalog\Enums\ServiceKind;
use App\Modules\Scheduling\Contracts\Availability;
use App\Modules\Scheduling\Data\AvailabilityQuery;
use App\Modules\Scheduling\Data\DaySlots;
use App\Modules\Scheduling\Data\ServiceSpec;
use App\Modules\Scheduling\Enums\Audience;
use App\Modules\Scheduling\Enums\IntervalKind;
use App\Modules\Scheduling\Models\BookingRule;
use App\Modules\Scheduling\Models\ScheduleTemplate;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Platform\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Алгоритм вільних слотів, версія 0 (арх. 6.1–6.2, задача 1.1.5).
 *
 * Що є: робочий час із тижневого шаблону, зайнятість активних записів із буферами, сітка з перезапуском від
 * кожного вільного проміжку, «хвіст впритул», мінімальний час до запису й горизонт для CLIENT, переведення
 * локального часу тенанта в UTC через Carbon.
 *
 * Перевизначення майстра (staff_services, задача 1.2.1) уже діють: тривалість і ціна serviceSpec — як у цього
 * майстра, а послуга, яку він не виконує, вікон не має.
 *
 * Чого ще немає (задачі 1.2.x): винятків розкладу (1.2.2), періодів правил — береться лише дефолтний рядок
 * (1.2.3), комбо з додатковими у виборі, «будь-якого майстра», ущільнення і прапорця recommended,
 * exclude_appointment_id для перенесення, кешу (1.2.4). Тобто зараз CLIENT отримує всю сітку після фільтрів
 * мінімального часу й горизонту — як з вимкненим ущільненням.
 *
 * Працює в транзакції тенанта (TenantDb::run або middleware tenant.*): усі дані — поточного тенанта під RLS.
 * Іншим модулям доступний через контракт Scheduling\Contracts\Availability (публічний запис, 1.1.6).
 */
#[Scoped]
final class AvailabilityEngine implements Availability
{
    /** Найдовший діапазон дат одного запиту: захист від запитів на роки вперед. */
    public const int MAX_DAYS = 93;

    public function __construct(
        private readonly TenantContext $context,
        private readonly TenantDirectory $tenants,
        private readonly ServiceDirectory $services,
        private readonly StaffOccupancy $occupancy,
        private readonly WorkIntervals $workIntervals,
        private readonly SlotGrid $grid,
    ) {}

    /**
     * Вікна по днях діапазону за зростанням дати. Для CLIENT дні до сьогодні й після горизонту не повертаються.
     * Майстер, послуга чи правила, з якими записатися не можна, дають порожній список.
     *
     * @return list<DaySlots>
     */
    public function slots(AvailabilityQuery $query): array
    {
        $tenantId = $this->context->requireTenantId();
        [$from, $to] = $this->dateRange($query);

        $timezone = $this->tenants->timezone($tenantId);
        $rules = BookingRule::query()->defaults()->first();
        $staff = $this->tenants->staffMember($query->staffId);
        // Ціна й тривалість — як у цього майстра (перевизначення staff_services, арх. 6.1); не виконує — null.
        $service = $this->services->forStaff($query->serviceId, $query->staffId);
        $isClient = $query->audience === Audience::Client;

        if ($timezone === null || $rules === null || $staff === null || ! $staff->isActive
            || ($isClient && ! $staff->isBookable) || ! $this->isBookable($service, $query->audience)) {
            return [];
        }

        /** @var ServiceDetails $service */
        $spec = new ServiceSpec(
            durationMin: $service->durationMin,
            bufferBeforeMin: $service->bufferBeforeMin ?? (int) $rules->default_buffer_before_min,
            bufferAfterMin: $service->bufferAfterMin ?? (int) $rules->default_buffer_after_min,
            priceAmount: $service->priceAmount,
        );
        // NULL — вікна впритул: крок дорівнює всьому, що займає запис (арх. 6.2).
        $step = $rules->slot_step_minutes ?? ($spec->durationMin + $spec->bufferBeforeMin + $spec->bufferAfterMin);
        $earliestStart = null;

        if ($isClient) {
            // Для клієнта — від сьогоднішньої дати тенанта до сьогодні + horizon_days включно.
            $today = self::date($query->now->setTimezone($timezone)->toDateString());
            $from = $from->max($today);
            $to = $to->min($today->addDays((int) $rules->horizon_days));
            $earliestStart = $query->now->getTimestamp() + (int) $rules->min_lead_minutes * 60;
        }

        if ($from->greaterThan($to)) {
            return [];
        }

        $templates = $this->templates($query->staffId, $from->toDateString(), $to->toDateString());
        $occupied = $this->occupied($query->staffId, $from, $to, $timezone);
        $result = [];

        for ($day = $from; $day->lessThanOrEqualTo($to); $day = $day->addDay()) {
            $date = $day->toDateString();
            $template = $templates->first(fn (ScheduleTemplate $t): bool => $t->valid_from->toDateString() <= $date
                && ($t->valid_to === null || $date <= $t->valid_to->toDateString()));

            $starts = [];

            if ($template !== null) {
                $work = $this->workIntervals->forDate($this->intervalsOf($template), $date, $timezone);
                $starts = $work === [] ? [] : $this->grid->candidates($work, $occupied, $spec, $step);
            }

            if ($earliestStart !== null) {
                $starts = array_values(array_filter($starts, static fn (int $t): bool => $t >= $earliestStart));
            }

            $result[] = new DaySlots(
                date: $date,
                staffId: $query->staffId,
                spec: $spec,
                starts: array_map(static fn (int $t): CarbonImmutable => CarbonImmutable::createFromTimestampUTC($t), $starts),
            );
        }

        return $result;
    }

    /**
     * @return array{CarbonImmutable, CarbonImmutable} дати як північ UTC (лише календарні дні, без часу)
     */
    private function dateRange(AvailabilityQuery $query): array
    {
        $from = self::date($query->from);
        $to = self::date($query->to);

        if ($to->lessThan($from) || $from->diffInDays($to) >= self::MAX_DAYS) {
            throw new InvalidArgumentException('Availability range must be 1..'.self::MAX_DAYS.' days.');
        }

        return [$from, $to];
    }

    /**
     * Календарна дата як північ UTC: так дати порівнюються й перебираються без впливу переходів на літній час.
     */
    private static function date(string $date): CarbonImmutable
    {
        $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $date, 'UTC');

        if ($parsed === null || $parsed->toDateString() !== $date) {
            throw new InvalidArgumentException("Availability dates must be Y-m-d, got [{$date}].");
        }

        return $parsed;
    }

    private function isBookable(?ServiceDetails $service, Audience $audience): bool
    {
        return $service !== null
            && $service->isActive
            && $service->kind !== ServiceKind::Addon
            && ($audience === Audience::Staff || $service->isBookableOnline);
    }

    /**
     * Версії шаблону майстра, що діють хоча б один день діапазону.
     *
     * @return Collection<int, ScheduleTemplate>
     */
    private function templates(string $staffId, string $from, string $to): Collection
    {
        return ScheduleTemplate::query()
            ->with('intervals')
            ->where('staff_id', $staffId)
            ->where('valid_from', '<=', $to)
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $from))
            ->orderBy('valid_from')
            ->get();
    }

    /**
     * @return list<array{weekday: int, start: string, end: string, kind: IntervalKind}>
     */
    private function intervalsOf(ScheduleTemplate $template): array
    {
        $intervals = [];

        foreach ($template->intervals as $interval) {
            $intervals[] = [
                'weekday' => $interval->weekday,
                'start' => $interval->start_time,
                'end' => $interval->end_time,
                'kind' => $interval->kind,
            ];
        }

        return $intervals;
    }

    /**
     * Зайнятості на весь діапазон із запасом у добу з кожного боку: буфери сусідніх днів можуть заходити в цей.
     *
     * @return list<array{int, int}>
     */
    private function occupied(string $staffId, CarbonImmutable $from, CarbonImmutable $to, string $timezone): array
    {
        $windowStart = CarbonImmutable::parse($from->toDateString(), $timezone)->subDay();
        $windowEnd = CarbonImmutable::parse($to->toDateString(), $timezone)->addDays(2);

        return array_map(
            static fn ($range): array => [$range->start->getTimestamp(), $range->end->getTimestamp()],
            $this->occupancy->occupied($staffId, $windowStart, $windowEnd),
        );
    }
}
