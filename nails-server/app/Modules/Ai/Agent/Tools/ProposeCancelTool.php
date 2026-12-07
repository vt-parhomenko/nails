<?php

namespace App\Modules\Ai\Agent\Tools;

use App\Modules\Ai\Agent\ToolError;
use App\Modules\Ai\Enums\PlanItemType;
use App\Modules\Ai\Plan\PlanItem;
use App\Modules\Booking\Enums\CancelReason;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Connection;

/**
 * propose_cancel (арх. 8.5.3, 8.5.7 сценарій 4) → пункт cancel_appointment з версією запису на час пропозиції: «відміна»
 * без вказівки на майстра — скасувала клієнтка (client_cancelled). notify_client лише зберігається в історії запису: на етапі 1
 * каналів немає, картка каже майстру повідомити самій.
 */
final class ProposeCancelTool extends ProposalTool
{
    public const array REASONS = ['client_cancelled', 'master_unavailable', 'other'];

    public function name(): string
    {
        return 'propose_cancel';
    }

    public function description(): string
    {
        return 'Запропонувати скасування одного запису (майстер підтвердить у картці). reason: client_cancelled (скасувала клієнтка — «відміна» без уточнень), master_unavailable (майстер не може), other.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'appointment_ref' => $schema->string()->description('a_ref запису')->required(),
            'reason' => $schema->string()->enum(self::REASONS)->required(),
            'notify_client' => $schema->boolean()->description('Повідомити клієнтку (з етапу 2; зараз зберігається в історії)'),
        ];
    }

    protected function statusText(array $arguments): string
    {
        return (string) __('agent.status.propose_cancel');
    }

    protected function items(Connection $db, array $arguments): array
    {
        $appointment = $this->appointment($db, $arguments['appointment_ref'] ?? null);
        $reason = self::reason($arguments['reason'] ?? null);

        return [new PlanItem(null, 0, '', PlanItemType::CancelAppointment, [
            'appointment_id' => $appointment->id,
            'reason' => $reason->value,
            'notify_client' => self::bool($arguments, 'notify_client'),
            'version' => $appointment->version,
        ])];
    }

    public static function reason(mixed $value): CancelReason
    {
        return is_string($value) && in_array($value, self::REASONS, true)
            ? CancelReason::from($value)
            : throw ToolError::invalid('reason must be one of '.implode(', ', self::REASONS));
    }
}
