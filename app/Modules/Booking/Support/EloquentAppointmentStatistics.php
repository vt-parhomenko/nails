<?php

namespace App\Modules\Booking\Support;

use App\Modules\Booking\Contracts\AppointmentStatistics;
use App\Modules\Booking\Data\ActorCancellations;
use App\Modules\Booking\Data\AppointmentStats;
use App\Modules\Booking\Data\ServiceUsage;
use App\Modules\Booking\Data\SourceUsage;
use App\Modules\Booking\Enums\AppointmentSource;
use App\Modules\Booking\Enums\AppointmentStatus;
use App\Modules\Booking\Enums\ReferralSource;
use App\Modules\Booking\Models\Appointment;
use App\Modules\Booking\Models\AppointmentItem;
use App\Modules\Catalog\Enums\ServiceKind;
use App\Platform\Audit\ActorKind;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Агрегати записів для статистики (задача 1.2.10, арх. 7.4). Кожен запит будується від моделей модуля, тож
 * TenantScope обмежує його поточним тенантом ще до RLS. Усе — агрегатами в БД, без завантаження записів.
 */
final class EloquentAppointmentStatistics implements AppointmentStatistics
{
    /** Візит — запис, крім скасованого й відхиленого (так само рахує visits_count клієнта, арх. 7.20). */
    private const array NOT_VISITS = [AppointmentStatus::Cancelled->value, AppointmentStatus::Declined->value];

    public function summary(CarbonImmutable $from, CarbonImmutable $to, ?string $staffId, int $topServices): AppointmentStats
    {
        $byStatus = array_fill_keys(array_map(static fn (AppointmentStatus $s): string => $s->value, AppointmentStatus::cases()), 0);
        $revenue = 0;

        $statusRows = $this->period($from, $to, $staffId)
            ->select('status')
            ->selectRaw('count(*) as appointments')
            // Виручка — фактичні суми виконаних записів (final_price_amount ставить «виконано» й автозавершення, 7.19).
            ->selectRaw('coalesce(sum(coalesce(final_price_amount, total_price_amount)), 0) as amount')
            ->groupBy('status')
            ->get();

        foreach ($statusRows as $row) {
            $byStatus[AppointmentStatus::from((string) $row->status)->value] = (int) $row->appointments;

            if ($row->status === AppointmentStatus::Completed->value) {
                $revenue = (int) $row->amount;
            }
        }

        $cancelledBy = [];
        $cancelRows = $this->period($from, $to, $staffId)
            ->where('status', AppointmentStatus::Cancelled->value)
            ->whereNotNull('cancelled_by')
            ->select('cancelled_by')
            ->selectRaw('count(*) as appointments')
            ->groupBy('cancelled_by')
            ->orderByDesc('appointments')
            ->orderBy('cancelled_by')
            ->get();

        foreach ($cancelRows as $row) {
            $cancelledBy[] = new ActorCancellations(ActorKind::from((string) $row->cancelled_by), (int) $row->appointments);
        }

        [$clients, $returning] = $this->clients($from, $to, $staffId);

        return new AppointmentStats(
            byStatus: $byStatus,
            cancelledBy: $cancelledBy,
            revenueAmount: $revenue,
            topServices: $this->topServices($from, $to, $staffId, $topServices),
            sources: $this->sources($from, $to, $staffId),
            clients: $clients,
            newClients: $clients - $returning,
            returningClients: $returning,
        );
    }

    /**
     * Записи, що починаються в [$from, $to), майстра $staffId або всіх.
     */
    private function period(CarbonImmutable $from, CarbonImmutable $to, ?string $staffId): Builder
    {
        return Appointment::query()->toBase()
            // Межі — з явним зсувом: значення не залежить від часового поясу сесії PostgreSQL.
            ->where('appointments.starts_at', '>=', $from->format('Y-m-d H:i:sP'))
            ->where('appointments.starts_at', '<', $to->format('Y-m-d H:i:sP'))
            ->when($staffId !== null, fn (Builder $query) => $query->where('appointments.staff_id', $staffId));
    }

    /**
     * @return list<ServiceUsage>
     */
    private function topServices(CarbonImmutable $from, CarbonImmutable $to, ?string $staffId, int $limit): array
    {
        if ($limit <= 0) {
            return [];
        }

        $rows = AppointmentItem::query()->toBase()
            ->join('appointments', function ($join): void {
                $join->on('appointments.tenant_id', '=', 'appointment_items.tenant_id')
                    ->on('appointments.id', '=', 'appointment_items.appointment_id');
            })
            ->where('appointments.status', AppointmentStatus::Completed->value)
            ->where('appointments.starts_at', '>=', $from->format('Y-m-d H:i:sP'))
            ->where('appointments.starts_at', '<', $to->format('Y-m-d H:i:sP'))
            ->when($staffId !== null, fn (Builder $query) => $query->where('appointments.staff_id', $staffId))
            ->select('appointment_items.service_id')
            // Назва й вид — з найновішого запису: послугу могли перейменувати, а знімок фіксує момент запису.
            ->selectRaw('(array_agg(appointment_items.name_snapshot order by appointments.starts_at desc, appointment_items.id desc))[1] as name')
            ->selectRaw('(array_agg(appointment_items.kind::text order by appointments.starts_at desc, appointment_items.id desc))[1] as kind')
            ->selectRaw('count(distinct appointments.id) as visits')
            ->groupBy('appointment_items.service_id')
            ->orderByDesc('visits')
            ->orderBy('name')
            ->orderBy('appointment_items.service_id')
            ->limit($limit)
            ->get();

        return array_values($rows->map(static fn (object $row): ServiceUsage => new ServiceUsage(
            serviceId: (string) $row->service_id,
            name: (string) $row->name,
            kind: ServiceKind::from((string) $row->kind),
            visits: (int) $row->visits,
        ))->all());
    }

    /**
     * @return list<SourceUsage>
     */
    private function sources(CarbonImmutable $from, CarbonImmutable $to, ?string $staffId): array
    {
        $rows = $this->period($from, $to, $staffId)
            ->select('source', 'referral_src')
            ->selectRaw('count(*) as appointments')
            ->groupBy('source', 'referral_src')
            ->orderByDesc('appointments')
            ->orderBy('source')
            ->orderByRaw('referral_src nulls first')
            ->get();

        return array_values($rows->map(static fn (object $row): SourceUsage => new SourceUsage(
            source: AppointmentSource::from((string) $row->source),
            referralSrc: $row->referral_src === null ? null : ReferralSource::from((string) $row->referral_src),
            appointments: (int) $row->appointments,
        ))->all());
    }

    /**
     * Клієнти з візитом у періоді й скільки з них мали візит раніше (до того ж майстра, якщо його задано).
     *
     * @return array{int, int}
     */
    private function clients(CarbonImmutable $from, CarbonImmutable $to, ?string $staffId): array
    {
        $visitors = $this->period($from, $to, $staffId)
            ->whereNotIn('appointments.status', self::NOT_VISITS)
            ->select('appointments.client_id')
            ->selectRaw(
                'exists (select from appointments earlier'
                .' where earlier.tenant_id = appointments.tenant_id and earlier.client_id = appointments.client_id'
                .' and earlier.status not in (?, ?) and earlier.starts_at < ?'
                .($staffId !== null ? ' and earlier.staff_id = appointments.staff_id' : '')
                .') as returning',
                [...self::NOT_VISITS, $from->format('Y-m-d H:i:sP')],
            )
            ->groupBy('appointments.tenant_id', 'appointments.client_id')
            ->when($staffId !== null, fn (Builder $query) => $query->groupBy('appointments.staff_id'));

        $row = DB::query()->fromSub($visitors, 'visitors')
            ->selectRaw('count(*) as clients')
            ->selectRaw('count(*) filter (where visitors.returning) as returning')
            ->first();

        return [(int) ($row->clients ?? 0), (int) ($row->returning ?? 0)];
    }
}
