<?php

namespace App\Modules\Ai\Agent\Tools;

use App\Modules\Ai\Agent\AgentText;
use App\Modules\Ai\Agent\ToolError;
use App\Modules\Booking\Enums\AppointmentStatus;
use App\Modules\Reporting\Contracts\Statistics;
use App\Modules\Reporting\Data\StatsSummary;
use App\Platform\Support\LocalDateRange;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Connection;

/**
 * get_stats (арх. 8.5.3, 7.22): числа з того самого підсумку, що GET /stats/summary (Reporting\Contracts\Statistics) —
 * записи, виручка чи скасування за сьогодні, цей тиждень (пн–нд), цей місяць або довільний період до 366 днів.
 * Власниця бачить студію (або майстра за master_ref), майстер студії — лише себе (як StatsPolicy).
 */
final class GetStatsTool extends MasterTool
{
    private const array PERIODS = ['today', 'week', 'month', 'custom'];

    private const array METRICS = ['bookings', 'revenue', 'cancellations'];

    public function __construct(ToolKit $kit, private readonly Statistics $statistics)
    {
        parent::__construct($kit);
    }

    public function name(): string
    {
        return 'get_stats';
    }

    public function description(): string
    {
        return 'Статистика: записи (bookings), виручка (revenue) чи скасування (cancellations) за сьогодні, цей тиждень, цей місяць або період (custom з date_from і date_to).';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'period' => $schema->string()->enum(self::PERIODS)->required(),
            'metric' => $schema->string()->enum(self::METRICS)->required(),
            'date_from' => $schema->string()->description('Для custom: перша дата YYYY-MM-DD'),
            'date_to' => $schema->string()->description('Для custom: остання дата YYYY-MM-DD'),
            'master_ref' => $schema->string()->description('ref майстра студії (m1…); лише для власниці. Без нього власниця бачить усю студію'),
        ];
    }

    protected function statusText(array $arguments): string
    {
        return (string) __('agent.status.get_stats');
    }

    protected function run(Connection $db, array $arguments): array
    {
        $period = self::string($arguments, 'period', 10);
        $metric = self::string($arguments, 'metric', 20);

        if (! in_array($period, self::PERIODS, true) || ! in_array($metric, self::METRICS, true)) {
            throw ToolError::invalid('period must be one of '.implode(', ', self::PERIODS).'; metric — '.implode(', ', self::METRICS));
        }

        $member = $this->ctx()->member;
        $staffId = isset($arguments['master_ref']) && $arguments['master_ref'] !== ''
            ? $this->staffFor($db, $arguments, allowAll: true)
            : $member->staffScope();
        $range = $this->period($period, $arguments);
        $summary = $this->statistics->summary($this->ctx()->tenantId(), $range, $staffId)
            ?? throw new ToolError('not_found', (string) __('agent.tools.not_found'));

        $data = $this->metric($metric, $summary);
        $periodText = AgentText::date($range->from->toDateString()).($range->days() > 1 ? ' — '.AgentText::date($range->to->toDateString()) : '');
        $title = (string) __('agent.card.stats_title', ['period' => $periodText]);
        $line = $this->line($metric, $summary);
        $this->present(['type' => 'lines', 'lines' => [$line], 'fallback_text' => $title.': '.$line], $title);

        return array_filter([
            'period' => ['from' => $range->from->toDateString(), 'to' => $range->to->toDateString()],
            'master_ref' => $staffId === null ? null : $this->masterRef($db, $staffId),
            'metric' => $metric,
        ], static fn (mixed $value): bool => $value !== null) + $data;
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function period(string $period, array $arguments): LocalDateRange
    {
        $today = $this->ctx()->today();
        $local = CarbonImmutable::parse($today, 'UTC');

        return match ($period) {
            'today' => LocalDateRange::fromStrings($today, $today),
            'week' => LocalDateRange::fromStrings(...$this->dates()->thisWeek($this->ctx()->now)),
            'month' => LocalDateRange::fromStrings($local->startOfMonth()->toDateString(), $local->endOfMonth()->toDateString()),
            default => $this->range($arguments, 'date_from', 'date_to', 366),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function metric(string $metric, StatsSummary $summary): array
    {
        $stats = $summary->appointments;

        return match ($metric) {
            'bookings' => [
                'total' => $stats->total(),
                'by_status' => $stats->byStatus,
                'clients' => ['total' => $stats->clients, 'new' => $stats->newClients, 'returning' => $stats->returningClients],
            ],
            'revenue' => [
                'revenue' => $stats->revenueAmount / 100,
                'currency' => $summary->currency,
                'completed' => $summary->completed(),
                'average_check' => $summary->averageCheckAmount() === null ? null : $summary->averageCheckAmount() / 100,
            ],
            default => [
                'cancelled' => $stats->count(AppointmentStatus::Cancelled),
                'by_client' => $summary->cancelledBy(StatsSummary::CLIENT_ACTORS),
                'by_staff' => $summary->cancelledBy(StatsSummary::STAFF_ACTORS),
                'by_other' => $summary->cancelledByOthers(),
                'no_show' => $stats->count(AppointmentStatus::NoShow),
            ],
        };
    }

    private function line(string $metric, StatsSummary $summary): string
    {
        $stats = $summary->appointments;

        return match ($metric) {
            'bookings' => (string) __('agent.card.stats_bookings', [
                'total' => $stats->total(), 'completed' => $summary->completed(), 'cancelled' => $stats->count(AppointmentStatus::Cancelled),
            ]),
            'revenue' => (string) __('agent.card.stats_revenue', [
                'revenue' => AgentText::money($stats->revenueAmount), 'currency' => $summary->currency, 'completed' => $summary->completed(),
            ]),
            default => (string) __('agent.card.stats_cancellations', [
                'total' => $stats->count(AppointmentStatus::Cancelled),
                'by_client' => $summary->cancelledBy(StatsSummary::CLIENT_ACTORS),
                'by_staff' => $summary->cancelledBy(StatsSummary::STAFF_ACTORS),
            ]),
        };
    }
}
