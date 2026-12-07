<?php

namespace App\Modules\Ai\Agent\Tools;

use App\Modules\Ai\Agent\ToolError;
use App\Modules\Ai\Enums\PlanItemType;
use App\Modules\Ai\Plan\PlanItem;
use App\Modules\Booking\Contracts\StaffAppointments;
use App\Modules\Booking\Data\AppointmentDigest;
use App\Modules\Booking\Data\AppointmentDigestQuery;
use App\Modules\Booking\Enums\AppointmentStatus;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Connection;

/**
 * propose_bulk_cancel (арх. 8.5.3, 8.5.7 сценарій 5) → N пунктів cancel_appointment: сервер розгортає період у окремі
 * пункти (кожен можна вимкнути в картці). «Мої записи» в студії — лише записи цього майстра (без master_ref — сам
 * учасник).
 */
final class ProposeBulkCancelTool extends ProposalTool
{
    public function __construct(ToolKit $kit, private readonly StaffAppointments $appointments)
    {
        parent::__construct($kit);
    }

    public function name(): string
    {
        return 'propose_bulk_cancel';
    }

    public function description(): string
    {
        return 'Запропонувати скасування всіх активних записів майстра за дату чи період (до 31 дня), за потреби в межах time_from–time_to. Кожен запис стане окремим пунктом картки.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'date_from' => $schema->string()->description('Дата YYYY-MM-DD')->required(),
            'date_to' => $schema->string()->description('Остання дата YYYY-MM-DD включно; без неї — лише date_from'),
            'time_from' => $schema->string()->description('Лише записи, що починаються не раніше HH:MM'),
            'time_to' => $schema->string()->description('Лише записи, що починаються раніше HH:MM'),
            'reason' => $schema->string()->enum(ProposeCancelTool::REASONS)->required(),
            'notify_clients' => $schema->boolean(),
            'master_ref' => $schema->string()->description('ref майстра студії; лише для власниці студії'),
        ];
    }

    protected function statusText(array $arguments): string
    {
        return (string) __('agent.status.propose_cancel');
    }

    protected function items(Connection $db, array $arguments): array
    {
        $range = $this->range($arguments, 'date_from', 'date_to', 31);
        $staffId = (string) $this->staffFor($db, $arguments);
        $from = $this->time($arguments, 'time_from', false);
        $to = $this->time($arguments, 'time_to', false);
        $reason = ProposeCancelTool::reason($arguments['reason'] ?? null);
        $tz = $this->ctx()->timezone();
        $digests = array_values(array_filter($this->appointments->digests($this->ctx()->member, new AppointmentDigestQuery(
            from: $range->startsAt($tz),
            to: $range->endsAt($tz),
            staffId: $staffId,
            statuses: [AppointmentStatus::Pending, AppointmentStatus::Confirmed],
            limit: AppointmentDigestQuery::MAX_LIMIT,
        )), fn (AppointmentDigest $a): bool => ($from === null || $this->clock($a->startsAt) >= $from) && ($to === null || $this->clock($a->startsAt) < $to)));

        if ($digests === []) {
            throw new ToolError('not_found', (string) __('agent.tools.no_appointments'));
        }

        return array_map(fn (AppointmentDigest $a): PlanItem => new PlanItem(null, 0, '', PlanItemType::CancelAppointment, [
            'appointment_id' => $a->id,
            'reason' => $reason->value,
            'notify_client' => self::bool($arguments, 'notify_clients'),
            'version' => $a->version,
        ]), $digests);
    }
}
