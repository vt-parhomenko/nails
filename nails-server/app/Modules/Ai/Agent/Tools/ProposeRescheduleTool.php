<?php

namespace App\Modules\Ai\Agent\Tools;

use App\Modules\Ai\Enums\PlanItemType;
use App\Modules\Ai\Plan\PlanItem;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Connection;

/**
 * propose_reschedule (арх. 8.5.3) → пункт reschedule_appointment: перенесення того самого запису (атомарно), з версією
 * запису на час пропозиції.
 */
final class ProposeRescheduleTool extends ProposalTool
{
    public function name(): string
    {
        return 'propose_reschedule';
    }

    public function description(): string
    {
        return 'Запропонувати перенесення запису на іншу дату й час (майстер підтвердить у картці). Перевір новий час check_slot з exclude_appointment_ref.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'appointment_ref' => $schema->string()->description('a_ref запису')->required(),
            'date' => $schema->string()->description('Нова дата YYYY-MM-DD')->required(),
            'time' => $schema->string()->description('Новий час HH:MM')->required(),
            'notify_client' => $schema->boolean(),
        ];
    }

    protected function statusText(array $arguments): string
    {
        return (string) __('agent.status.propose_reschedule');
    }

    protected function items(Connection $db, array $arguments): array
    {
        $appointment = $this->appointment($db, $arguments['appointment_ref'] ?? null);
        $date = (string) $this->date($arguments, 'date');
        $time = (string) $this->time($arguments, 'time');

        return [new PlanItem(null, 0, '', PlanItemType::RescheduleAppointment, [
            'appointment_id' => $appointment->id,
            'start' => $this->dates()->at($date, $time)->setTimezone($this->ctx()->timezone())->toIso8601String(),
            'notify_client' => self::bool($arguments, 'notify_client'),
            'version' => $appointment->version,
        ])];
    }
}
