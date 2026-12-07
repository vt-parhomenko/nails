<?php

namespace App\Modules\Ai\Agent\Tools;

use App\Modules\Ai\Agent\AgentText;
use App\Modules\Ai\Agent\ToolError;
use App\Modules\Ai\Enums\AgentRefType;
use App\Modules\Booking\Contracts\StaffAppointments;
use App\Modules\Booking\Data\AppointmentDigest;
use App\Modules\Booking\Data\AppointmentDigestQuery;
use App\Modules\Booking\Enums\AppointmentStatus;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Connection;

/**
 * get_appointments (арх. 8.5.3, 8.5.7 сценарії 4–5): записи за період до 31 дня, за потреби — на точний час, однієї
 * клієнтки, статусу чи майстра. Без master_ref — свої записи («мої» в студії — лише цього майстра); власниця може
 * передати master_ref = «all» — усі майстри. Типово без скасованих і відхилених.
 */
final class GetAppointmentsTool extends MasterTool
{
    public const int MAX_DAYS = 31;

    private const int LIMIT = 50;

    /** status інструмента → статуси записів. */
    private const array STATUSES = [
        'active' => ['pending', 'confirmed'],
        'pending' => ['pending'],
        'confirmed' => ['confirmed'],
        'completed' => ['completed'],
        'cancelled' => ['cancelled'],
        'declined' => ['declined'],
        'no_show' => ['no_show'],
        'any' => [],
    ];

    public function __construct(ToolKit $kit, private readonly StaffAppointments $appointments)
    {
        parent::__construct($kit);
    }

    public function name(): string
    {
        return 'get_appointments';
    }

    public function description(): string
    {
        return 'Список записів за датою чи періодом (до 31 дня), за потреби на точний час (time), однієї клієнтки (client_ref) чи статусу. Без master_ref — записи самого майстра; власниця студії може передати master_ref="all". Типово без скасованих.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'date_from' => $schema->string()->description('Дата YYYY-MM-DD')->required(),
            'date_to' => $schema->string()->description('Остання дата YYYY-MM-DD включно; без неї — лише date_from'),
            'time' => $schema->string()->description('Лише записи, що починаються о HH:MM'),
            'client_ref' => $schema->string()->description('c_ref клієнтки'),
            'status' => $schema->string()->enum(array_keys(self::STATUSES))->description('active — очікують і підтверджені; any — усі, зокрема скасовані'),
            'master_ref' => $schema->string()->description('ref майстра студії (m1…) або «all»; лише для власниці студії'),
        ];
    }

    protected function statusText(array $arguments): ?string
    {
        $from = self::string($arguments, 'date_from', 10);

        return $from === null ? null : (string) __('agent.status.get_appointments', ['date' => self::dateText($from)]);
    }

    protected function run(Connection $db, array $arguments): array
    {
        $range = $this->range($arguments, 'date_from', 'date_to', self::MAX_DAYS);
        $staffId = $this->staffFor($db, $arguments, allowAll: true);
        $time = $this->time($arguments, 'time', false);
        $status = self::string($arguments, 'status', 20);
        $clientRef = $arguments['client_ref'] ?? null;
        $clientId = $clientRef === null || $clientRef === '' ? null : $this->resolve($db, AgentRefType::Client, $clientRef);

        if ($status !== null && ! array_key_exists($status, self::STATUSES)) {
            throw ToolError::invalid('status must be one of '.implode(', ', array_keys(self::STATUSES)));
        }

        $statuses = $status === null
            ? [AppointmentStatus::Pending, AppointmentStatus::Confirmed, AppointmentStatus::Completed, AppointmentStatus::NoShow]
            : array_map(static fn (string $s): AppointmentStatus => AppointmentStatus::from($s), self::STATUSES[$status]);
        $tz = $this->ctx()->timezone();
        $digests = $this->appointments->digests($this->ctx()->member, new AppointmentDigestQuery(
            from: $range->startsAt($tz),
            to: $range->endsAt($tz),
            staffId: $staffId,
            clientId: $clientId,
            statuses: $statuses,
            limit: self::LIMIT + 1,
        ));

        if ($time !== null) {
            $digests = array_values(array_filter($digests, fn (AppointmentDigest $a): bool => $this->clock($a->startsAt) === $time));
        }

        $truncated = count($digests) > self::LIMIT;
        $digests = array_slice($digests, 0, self::LIMIT);
        $rows = [];
        $lines = [];

        foreach ($digests as $a) {
            $rows[] = array_filter([
                'a_ref' => $this->ref($db, AgentRefType::Appointment, $a->id),
                'date' => $this->localDate($a->startsAt),
                'start' => $this->clock($a->startsAt),
                'end' => $this->clock($a->endsAt),
                'client' => ['c_ref' => $this->ref($db, AgentRefType::Client, $a->clientId), 'name' => $a->clientName],
                'services' => array_column($a->services, 'name'),
                'service_refs' => array_map(fn (string $id): string => $this->ref($db, AgentRefType::Service, $id), array_column($a->services, 'id')),
                'status' => $a->status->value,
                'source' => $a->source->value,
                'master_ref' => $staffId === null ? $this->masterRef($db, $a->staffId) : null,
            ], static fn (mixed $value): bool => $value !== null);
            $lines[] = ($range->days() > 1 ? AgentText::date($this->localDate($a->startsAt)).' ' : '').(string) __('agent.card.appointment_line', [
                'time' => $this->clock($a->startsAt).'–'.$this->clock($a->endsAt),
                'client' => AgentText::shortName($a->clientName),
                'services' => implode(', ', array_column($a->services, 'name')),
            ]);
        }

        $period = AgentText::date($range->from->toDateString()).($range->days() > 1 ? ' — '.AgentText::date($range->to->toDateString()) : '').($time === null ? '' : ', '.$time);
        $title = (string) __('agent.card.appointments_title', ['period' => $period]);
        $lines = $lines === [] ? [(string) __('agent.card.appointments_empty')] : $lines;
        $this->present(['type' => 'lines', 'lines' => $lines, 'fallback_text' => $title.': '.implode('; ', $lines)], $title);

        return array_filter([
            'appointments' => $rows,
            'count' => count($rows),
            'truncated' => $truncated ?: null,
        ], static fn (mixed $value): bool => $value !== null);
    }
}
