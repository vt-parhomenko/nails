<?php

namespace App\Modules\Scheduling\Availability;

use App\Modules\Catalog\Data\ServiceDetails;
use App\Modules\Catalog\Enums\ServiceKind;
use App\Modules\Scheduling\Data\AvailabilityQuery;
use App\Modules\Scheduling\Data\DaySlots;
use App\Modules\Scheduling\Data\ServiceSpec;
use App\Modules\Scheduling\Data\Slot;
use App\Modules\Scheduling\Data\StaffSlot;
use App\Modules\Scheduling\Enums\NotOfferedReason;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Platform\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Config\Repository as Config;
use LogicException;

/**
 * Кеш доступності для показу вікон (арх. 6.5): сторінка запису й API майстра. Повторна перевірка запису під lock
 * сюди не ходить — вона викликає рушій напряму (контракт Availability), без кешу.
 *
 * - Ключ: avail:{tenant}:{calendar_version}:{sha256 запиту}. calendar_version зростає в тій самій транзакції, що
 *   й зміна записів, розкладу, правил чи послуг, тож після коміту зміни старі ключі просто більше не читаються.
 *   Версія читається до даних, тож під ключем версії v ніколи не лежать дані, старіші за v.
 * - Вікна залежать і від часу (мінімальний час, «сьогодні»), тому рахуються на початок наступної хвилини: now у
 *   запиті округлюється вгору до хвилини й входить у ключ. Так результат однаковий з кешем і без, а вікно, показане
 *   протягом хвилини, ще проходить мінімальний час на сервері.
 * - Сховище — кеш за замовчуванням (redis-cache, allkeys-lru); у ньому лише масиви скалярів (ніяких об'єктів PHP:
 *   cache.serializable_classes = false). TTL — booking.availability_cache_ttl (0 вимикає кеш).
 */
#[Scoped]
final readonly class AvailabilityCache
{
    /**
     * Формат encode(): входить у ключ, тож після зміни формату записи старого вже не читаються (2 — причина
     * NotOfferedReason і кроки сітки, задача 1.4.13).
     */
    public const int FORMAT = 2;

    public function __construct(
        private TenantContext $context,
        private TenantDirectory $tenants,
        private AvailabilityEngine $engine,
        private CacheFactory $cache,
        private Config $config,
    ) {}

    /**
     * @return list<DaySlots>
     */
    public function slots(AvailabilityQuery $query): array
    {
        $query = $query->withNow(self::nextMinute($query->now));
        $ttl = (int) $this->config->get('booking.availability_cache_ttl', 0);

        if ($ttl <= 0) {
            return $this->engine->slots($query);
        }

        $tenantId = $this->context->requireTenantId();
        $version = $this->tenants->calendarVersion($tenantId) ?? throw new LogicException('The tenant is not visible.');
        $key = self::key($tenantId, $version, $query);
        $store = $this->cache->store();
        $cached = $store->get($key);

        if (is_array($cached)) {
            return self::decode($cached);
        }

        $days = $this->engine->slots($query);
        $store->put($key, self::encode($days), $ttl);

        return $days;
    }

    public static function key(string $tenantId, int $calendarVersion, AvailabilityQuery $query): string
    {
        $fingerprint = hash('sha256', json_encode([
            'format' => self::FORMAT,
            'staff' => $query->staffId,
            'service' => $query->serviceId,
            'addons' => $query->addonIds,
            'from' => $query->from,
            'to' => $query->to,
            'audience' => $query->audience->value,
            'now' => $query->now->getTimestamp(),
            'exclude' => $query->excludeAppointmentId,
            'any_of' => $query->anyOf,
        ], JSON_THROW_ON_ERROR));

        return "avail:{$tenantId}:{$calendarVersion}:{$fingerprint}";
    }

    /** Початок наступної хвилини (або сама хвилина, якщо секунд немає). */
    public static function nextMinute(CarbonImmutable $now): CarbonImmutable
    {
        $timestamp = $now->getTimestamp();
        $rounded = intdiv($timestamp + 59, 60) * 60;

        return CarbonImmutable::createFromTimestampUTC($rounded);
    }

    /**
     * @param  list<DaySlots>  $days
     * @return list<array<string, mixed>>
     */
    public static function encode(array $days): array
    {
        return array_map(static fn (DaySlots $day): array => [
            'date' => $day->date,
            'specs' => array_map(static fn (ServiceSpec $spec): array => [
                'd' => $spec->durationMin,
                'bb' => $spec->bufferBeforeMin,
                'ba' => $spec->bufferAfterMin,
                'price' => $spec->priceAmount,
                'services' => array_map(static fn (ServiceDetails $s): array => [
                    $s->id, $s->kind->value, $s->name, $s->durationMin, $s->priceAmount, $s->bufferBeforeMin,
                    $s->bufferAfterMin, $s->isActive, $s->isBookableOnline, $s->priceIsFrom,
                ], $spec->services),
            ], $day->specs),
            'slots' => array_map(static fn (Slot $slot): array => [
                $slot->start->getTimestamp(),
                array_map(static fn (StaffSlot $s): array => [$s->staffId, $s->recommended, $s->gapMinutes, $s->notOfferedReason?->value], $slot->staff),
            ], $day->slots),
            'steps' => $day->steps,
        ], $days);
    }

    /**
     * @param  array<mixed>  $cached
     * @return list<DaySlots>
     */
    public static function decode(array $cached): array
    {
        $days = [];

        /** @var array{date: string, specs: array<string, array{d: int, bb: int, ba: int, price: int, services: list<array{string, string, string, int, int, int|null, int|null, bool, bool, bool}>}>, slots: list<array{int, list<array{string, bool, int|null, string|null}>}>, steps: array<string, int>} $day */
        foreach ($cached as $day) {
            $specs = [];

            foreach ($day['specs'] as $staffId => $spec) {
                $specs[(string) $staffId] = new ServiceSpec($spec['d'], $spec['bb'], $spec['ba'], $spec['price'], array_map(
                    static fn (array $s): ServiceDetails => new ServiceDetails($s[0], ServiceKind::from($s[1]), $s[2], $s[3], $s[4], $s[5], $s[6], $s[7], $s[8], $s[9]),
                    $spec['services'],
                ));
            }

            $days[] = new DaySlots($day['date'], $specs, array_map(static fn (array $slot): Slot => new Slot(
                CarbonImmutable::createFromTimestampUTC($slot[0]),
                array_map(static fn (array $s): StaffSlot => new StaffSlot($s[0], $s[1], $s[2], $s[3] === null ? null : NotOfferedReason::from($s[3])), $slot[1]),
            ), $day['slots']), $day['steps']);
        }

        return $days;
    }
}
