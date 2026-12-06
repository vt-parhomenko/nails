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
use App\Modules\Scheduling\Support\EffectiveRules;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Platform\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Container\Attributes\Scoped;
use InvalidArgumentException;

/**
 * Алгоритм вільних слотів, версія 0 (арх. 6.1–6.2, задача 1.1.5).
 *
 * Що є: робочий час — тижневий шаблон із винятками розкладу (EffectiveSchedule, задача 1.2.2), правила запису на
 * кожну дату — дефолт із періодом (EffectiveRules, задача 1.2.3: буфери, крок, мінімальний час, горизонт), зайнятість
 * активних записів із буферами, сітка з перезапуском від кожного вільного проміжку, «хвіст впритул», мінімальний час
 * до запису й горизонт для CLIENT, переведення локального часу тенанта в UTC через Carbon.
 *
 * Перевизначення майстра (staff_services, задача 1.2.1) уже діють: тривалість і ціна serviceSpec — як у цього
 * майстра, а послуга, яку він не виконує, вікон не має.
 *
 * Чого ще немає (задача 1.2.4): комбо з додатковими у виборі, «будь-якого майстра», ущільнення і прапорця recommended,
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
        private readonly EffectiveSchedule $schedule,
        private readonly EffectiveRules $rules,
        private readonly SlotGrid $grid,
    ) {}

    /**
     * Вікна по днях діапазону за зростанням дати. Для CLIENT дні до сьогодні й після горизонту своєї дати не повертаються.
     * Майстер, послуга чи правила, з якими записатися не можна, дають порожній список.
     *
     * @return list<DaySlots>
     */
    public function slots(AvailabilityQuery $query): array
    {
        $tenantId = $this->context->requireTenantId();
        [$from, $to] = $this->dateRange($query);

        $timezone = $this->tenants->timezone($tenantId);
        $rules = $this->rules->timeline($from->toDateString(), $to->toDateString());
        $staff = $this->tenants->staffMember($query->staffId);
        // Ціна й тривалість — як у цього майстра (перевизначення staff_services, арх. 6.1); не виконує — null.
        $service = $this->services->forStaff($query->serviceId, $query->staffId);
        $isClient = $query->audience === Audience::Client;

        if ($timezone === null || $rules === null || $staff === null || ! $staff->isActive
            || ($isClient && ! $staff->isBookable) || ! $this->isBookable($service, $query->audience)) {
            return [];
        }

        /** @var ServiceDetails $service */
        $today = null;

        if ($isClient) {
            // Для клієнта — від сьогоднішньої дати тенанта; далі найбільшого горизонту (дефолт чи період) — нічого.
            $today = self::date($query->now->setTimezone($timezone)->toDateString());
            $from = $from->max($today);
            $to = $to->min($today->addDays($rules->maxHorizonDays()));
        }

        if ($from->greaterThan($to)) {
            return [];
        }

        $dates = EffectiveSchedule::dates($from->toDateString(), $to->toDateString());
        $plans = $this->schedule->dayPlans([$query->staffId], $dates, $timezone)[$query->staffId] ?? [];
        $occupied = $this->occupied($query->staffId, $from, $to, $timezone);
        $result = [];

        foreach ($dates as $date) {
            // Ефективні правила саме цієї дати: дефолт і період, що її містить (арх. 4.4, задача 1.2.3).
            $dayRules = $rules->for($date);

            // Горизонт — за правилами дати: дата за ним клієнту не повертається, навіть якщо пізніші дати
            // іншого періоду ще в межах свого горизонту.
            if ($today !== null && $date > $today->addDays($dayRules->horizonDays)->toDateString()) {
                continue;
            }

            $spec = new ServiceSpec(
                durationMin: $service->durationMin,
                bufferBeforeMin: $service->bufferBeforeMin ?? $dayRules->defaultBufferBeforeMin,
                bufferAfterMin: $service->bufferAfterMin ?? $dayRules->defaultBufferAfterMin,
                priceAmount: $service->priceAmount,
            );
            // NULL — вікна впритул: крок дорівнює всьому, що займає запис (арх. 6.2).
            $step = $dayRules->slotStepMinutes ?? ($spec->durationMin + $spec->bufferBeforeMin + $spec->bufferAfterMin);

            $work = $plans[$date]['work'] ?? [];
            $starts = $work === [] ? [] : $this->grid->candidates($work, $occupied, $spec, $step);

            if ($isClient) {
                $earliestStart = $query->now->getTimestamp() + $dayRules->minLeadMinutes * 60;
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
