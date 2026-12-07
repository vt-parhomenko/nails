<?php

namespace App\Modules\Ai\Agent\Tools;

use App\Modules\Ai\Agent\AgentText;
use App\Modules\Scheduling\Contracts\StaffCalendars;
use App\Platform\Support\TimeRange;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Connection;

/**
 * get_schedule (арх. 8.5.3): ефективний графік майстра по датах (тижневий шаблон із винятками, вихідні) і кількість
 * записів кожного дня, до 31 дня.
 */
final class GetScheduleTool extends MasterTool
{
    public const int MAX_DAYS = 31;

    public function __construct(ToolKit $kit, private readonly StaffCalendars $calendars)
    {
        parent::__construct($kit);
    }

    public function name(): string
    {
        return 'get_schedule';
    }

    public function description(): string
    {
        return 'Графік майстра по датах (робочі години й перерви з урахуванням винятків, вихідні) і скільки записів у кожен день; до 31 дня. Для «який у мене розклад на наступний тиждень» і перед змінами розкладу.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'date_from' => $schema->string()->description('Перша дата YYYY-MM-DD')->required(),
            'date_to' => $schema->string()->description('Остання дата YYYY-MM-DD включно (не далі 31 дня від першої)')->required(),
            'master_ref' => $schema->string()->description('ref майстра студії (m1…); лише для власниці студії.'),
        ];
    }

    protected function statusText(array $arguments): ?string
    {
        $from = self::string($arguments, 'date_from', 10);
        $to = self::string($arguments, 'date_to', 10) ?? $from;

        return $from === null ? null : (string) __('agent.status.get_schedule', ['from' => self::dateText($from), 'to' => self::dateText((string) $to)]);
    }

    protected function run(Connection $db, array $arguments): array
    {
        $staffId = (string) $this->staffFor($db, $arguments);
        $range = $this->range($arguments, 'date_from', 'date_to', self::MAX_DAYS);
        $calendar = $this->calendars->build($this->ctx()->tenant, $range, [$staffId]);
        $days = [];
        $lines = [];

        foreach ($calendar->days as $day) {
            $staffDay = $day->staff[0];
            $work = array_map(fn (TimeRange $r): string => $this->clock($r->start).'–'.$this->clock($r->end), $staffDay->work);
            $breaks = array_map(fn (TimeRange $r): string => $this->clock($r->start).'–'.$this->clock($r->end), $staffDay->breaks);
            $weekday = CarbonImmutable::parse($day->date, 'UTC')->dayOfWeekIso;

            $days[] = [
                'date' => $day->date,
                'weekday' => AgentText::weekdayShort($weekday),
                'day_off' => $work === [],
                'work' => $work,
                'breaks' => $breaks,
                'appointments' => count($staffDay->appointments),
            ];

            $lines[] = AgentText::date($day->date).': '.($work === []
                ? (string) __('agent.prompt.day_off')
                : AgentText::workDay($staffDay->work, $staffDay->breaks, $this->ctx()->timezone())
                    .' · '.__('agent.prompt.appointments', ['count' => count($staffDay->appointments)]));
        }

        $title = AgentText::date($range->from->toDateString(), true).' — '.AgentText::date($range->to->toDateString());
        $this->present(['type' => 'lines', 'lines' => $lines, 'fallback_text' => implode('; ', $lines)], $title);

        return array_filter([
            'master_ref' => $this->masterRef($db, $staffId),
            'days' => $days,
        ], static fn (mixed $value): bool => $value !== null);
    }
}
