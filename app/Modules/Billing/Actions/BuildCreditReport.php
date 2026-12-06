<?php

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Data\CreditReportRow;
use App\Modules\Billing\Support\CreditCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use InvalidArgumentException;
use stdClass;

/**
 * Звіт оператора за період (credits:report, арх. 14.7): нараховано й витрачено (кредити, з журналу), собівартість за
 * видами й кількість фактів (usage_events, віднесені до періоду записом usage у журналі; повернуті не рахуються).
 *
 * Лише читає з'єднання викликача: з тенантом — під nails_app у TenantDb::run() (RLS показує лише його), без тенанта —
 * міжтенантний звіт під nails_ops (OpsDb, арх. 5.5).
 */
final class BuildCreditReport
{
    /**
     * @param  string|null  $month  РРРР-ММ; null — поточний місяць за Києвом
     * @return list<CreditReportRow>
     *
     * @throws InvalidArgumentException неприпустимий місяць
     */
    public function handle(Connection $db, ?string $month, ?string $tenantId = null): array
    {
        if ($month !== null && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) !== 1) {
            throw new InvalidArgumentException("Not a month: [{$month}].");
        }

        $period = $month === null ? CreditCalendar::period(CarbonImmutable::now()) : $month.'-01';
        $tenantFilter = $tenantId === null ? '' : 'and t.id = ?';
        $bindings = $tenantId === null ? [$period] : [$period, $tenantId];

        $totals = $db->select(<<<SQL
            select t.id as tenant_id, t.slug,
                   coalesce(sum(l.credits) filter (where l.entry_type = 'grant'), 0) as granted,
                   coalesce(sum(-l.credits) filter (where l.entry_type in ('usage', 'adjustment', 'refund')), 0) as spent
              from public.tenants t
              join public.credit_ledger l on l.tenant_id = t.id and l.period = ?::date
             where true {$tenantFilter}
             group by t.id, t.slug
             order by t.slug
            SQL, $bindings);

        $costs = [];

        foreach ($db->select(<<<SQL
            select e.tenant_id, e.kind, sum(e.cost_micros) as cost, count(*) as events
              from public.credit_ledger l
              join public.usage_events e on e.tenant_id = l.tenant_id and e.id = l.usage_event_id
              join public.tenants t on t.id = l.tenant_id
             where l.entry_type = 'usage' and l.period = ?::date and e.status <> 'refunded' {$tenantFilter}
             group by e.tenant_id, e.kind
            SQL, $bindings) as $row) {
            $costs[(string) $row->tenant_id]['kinds'][(string) $row->kind] = (int) $row->cost;
            $costs[(string) $row->tenant_id]['events'] = ($costs[(string) $row->tenant_id]['events'] ?? 0) + (int) $row->events;
        }

        return array_values(array_map(fn (stdClass $row): CreditReportRow => new CreditReportRow(
            tenantId: (string) $row->tenant_id,
            slug: (string) $row->slug,
            period: $period,
            granted: (int) $row->granted,
            spent: (int) $row->spent,
            costByKind: $costs[(string) $row->tenant_id]['kinds'] ?? [],
            events: $costs[(string) $row->tenant_id]['events'] ?? 0,
        ), array_filter($totals, fn (mixed $row): bool => $row instanceof stdClass)));
    }
}
