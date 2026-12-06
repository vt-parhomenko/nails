<?php

namespace App\Platform\Realtime;

/**
 * Подія calendar.changed {from, to} (арх. 7.7): записи чи розклад майстрів змінилися на ці локальні дати Y-m-d
 * включно; to = null — безстроково (нова версія тижневого шаблону). Застосунок перезапитує відкритий екран, якщо
 * його дати перетинаються з діапазоном (RefreshCoordinator, арх. 10.13). Одна публікація на всіх зачеплених майстрів:
 * топіки майстрів — канонічний і альтернативні, тож власник, підписаний на всіх, отримує одну подію.
 */
final readonly class CalendarChanged
{
    public const string TYPE = 'calendar.changed';

    public function __construct(private RealtimeTopics $topics) {}

    /**
     * @param  non-empty-list<string>  $staffIds
     */
    public function update(string $tenantId, array $staffIds, string $from, ?string $to): RealtimeUpdate
    {
        $topics = array_map(fn (string $staffId): string => $this->topics->staff($tenantId, $staffId), array_values(array_unique($staffIds)));

        return new RealtimeUpdate($topics, self::TYPE, ['from' => $from, 'to' => $to]);
    }
}
