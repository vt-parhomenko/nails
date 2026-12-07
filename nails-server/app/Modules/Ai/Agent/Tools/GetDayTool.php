<?php

namespace App\Modules\Ai\Agent\Tools;

use App\Modules\Ai\Agent\AgentText;
use App\Modules\Ai\Agent\Gaps;
use App\Modules\Ai\Enums\AgentRefType;
use App\Modules\Booking\Contracts\StaffAppointments;
use App\Modules\Booking\Data\AppointmentDigest;
use App\Modules\Booking\Data\AppointmentDigestQuery;
use App\Modules\Scheduling\Contracts\StaffCalendars;
use App\Platform\Support\TimeRange;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Connection;

/**
 * get_day (арх. 8.5.3): день майстра — робочі інтервали, перерви, записи (a_ref, час, клієнтка c_ref і ім'я, послуги,
 * статус, джерело) і вільні проміжки (робочий час мінус перерви й зайнятість записів із буферами).
 */
final class GetDayTool extends MasterTool
{
    public function __construct(
        ToolKit $kit,
        private readonly StaffCalendars $calendars,
        private readonly StaffAppointments $appointments,
    ) {
        parent::__construct($kit);
    }

    public function name(): string
    {
        return 'get_day';
    }

    public function description(): string
    {
        return 'День майстра на дату: робочі години, перерви, усі записи (a_ref, час, клієнтка c_ref, послуги, статус) і вільні проміжки. Для питань «що в мене завтра», «коли вільно в середу».';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'date' => $schema->string()->description('Дата YYYY-MM-DD')->required(),
            'master_ref' => $schema->string()->description('ref майстра студії (m1…); лише для власниці студії. Без нього — свій день.'),
        ];
    }

    protected function statusText(array $arguments): ?string
    {
        $date = self::string($arguments, 'date', 10);

        return $date === null ? null : (string) __('agent.status.get_day', ['date' => self::dateText($date)]);
    }

    protected function run(Connection $db, array $arguments): array
    {
        $staffId = (string) $this->staffFor($db, $arguments);
        $range = $this->range($arguments, 'date', null, 1);
        $date = $range->from->toDateString();
        $tz = $this->ctx()->timezone();
        $day = $this->calendars->build($this->ctx()->tenant, $range, [$staffId])->days[0]->staff[0];
        $digests = $this->appointments->digests($this->ctx()->member, new AppointmentDigestQuery(
            from: $range->startsAt($tz),
            to: $range->endsAt($tz),
            staffId: $staffId,
            limit: 100,
        ));

        $work = array_map(static fn (TimeRange $r): array => [$r->start->getTimestamp(), $r->end->getTimestamp()], $day->work);
        $breaks = array_map(static fn (TimeRange $r): array => [$r->start->getTimestamp(), $r->end->getTimestamp()], $day->breaks);
        $busy = array_map(static fn (AppointmentDigest $a): array => [
            $a->startsAt->getTimestamp() - $a->bufferBeforeMin * 60,
            $a->endsAt->getTimestamp() + $a->bufferAfterMin * 60,
        ], array_values(array_filter($digests, static fn (AppointmentDigest $a): bool => $a->status->occupiesSlot())));
        $free = Gaps::subtract(Gaps::subtract($work, $breaks), $busy);

        $appointments = [];
        $lines = [];

        foreach ($digests as $a) {
            $appointments[] = [
                'a_ref' => $this->ref($db, AgentRefType::Appointment, $a->id),
                'start' => $this->clock($a->startsAt),
                'end' => $this->clock($a->endsAt),
                'client' => ['c_ref' => $this->ref($db, AgentRefType::Client, $a->clientId), 'name' => $a->clientName],
                'services' => array_column($a->services, 'name'),
                'status' => $a->status->value,
                'source' => $a->source->value,
            ];

            if ($a->status->occupiesSlot()) {
                $lines[] = (string) __('agent.card.appointment_line', [
                    'time' => $this->clock($a->startsAt).'–'.$this->clock($a->endsAt),
                    'client' => AgentText::shortName($a->clientName),
                    'services' => implode(', ', array_column($a->services, 'name')),
                ]);
            }
        }

        $title = AgentText::date($date, true);
        $this->present([
            'type' => 'lines',
            'lines' => $day->work === [] ? [(string) __('agent.card.day_off', ['date' => $title])] : ($lines === [] ? [(string) __('agent.card.appointments_empty')] : $lines),
            'fallback_text' => $title.': '.($lines === [] ? (string) __('agent.card.appointments_empty') : implode('; ', $lines)),
        ], $title);

        return array_filter([
            'date' => $date,
            'weekday' => AgentText::weekdayShort($range->from->dayOfWeekIso),
            'master_ref' => $this->masterRef($db, $staffId),
            'day_off' => $day->work === [],
            'work' => $this->spans($work),
            'breaks' => $this->spans($breaks),
            'appointments' => $appointments,
            'free' => array_map(fn (array $gap): array => $this->span($gap) + ['minutes' => intdiv($gap[1] - $gap[0], 60)], $free),
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * @param  list<array{int, int}>  $spans
     * @return list<array{start: string, end: string}>
     */
    private function spans(array $spans): array
    {
        return array_map(fn (array $span): array => $this->span($span), $spans);
    }

    /**
     * @param  array{int, int}  $span
     * @return array{start: string, end: string}
     */
    private function span(array $span): array
    {
        $tz = $this->ctx()->timezone();

        return [
            'start' => CarbonImmutable::createFromTimestampUTC($span[0])->setTimezone($tz)->format('H:i'),
            'end' => CarbonImmutable::createFromTimestampUTC($span[1])->setTimezone($tz)->format('H:i'),
        ];
    }
}
