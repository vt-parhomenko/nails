<?php

namespace App\Modules\Ai\Agent\Tools;

use App\Modules\Ai\Agent\ToolError;
use App\Modules\Ai\Enums\AgentRefType;
use App\Modules\Ai\Enums\PlanItemType;
use App\Modules\Ai\Plan\BroadcastText;
use App\Modules\Ai\Plan\PlanItem;
use App\Modules\Clients\Contracts\ClientDirectory;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Connection;

/**
 * draft_broadcast (арх. 8.5.3, 8.5.7 сценарій 5) → send_broadcast. Сервер перевіряє плейсхолдери ({ім'я}, {дата},
 * {час}, {посилання}), забороняє сторонні посилання й SMS довші за 134 символи. **Етап 1:** каналів немає — нічого не
 * надсилається й outbox не пишеться; картка дає майстру ручні дії для кожної клієнтки з персоналізованим текстом.
 */
final class DraftBroadcastTool extends ProposalTool
{
    public const array PURPOSES = ['cancellation_apology', 'reschedule_offer', 'custom'];

    public function __construct(ToolKit $kit, private readonly ClientDirectory $clients)
    {
        parent::__construct($kit);
    }

    public function name(): string
    {
        return 'draft_broadcast';
    }

    public function description(): string
    {
        return "Чернетка повідомлення клієнткам (майстер побачить і змінить текст у картці). recipients: {appointment_refs} або {client_refs}. text — з плейсхолдерами {ім'я}, {дата}, {час}, {посилання} (посилання на запис — лише через {посилання}, інших посилань не можна); sms_text — коротка версія до 134 символів. Поки каналів немає, майстер надішле сама зі свого телефона.";
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'recipients' => $schema->object([
                'appointment_refs' => $schema->array()->items($schema->string()),
                'client_refs' => $schema->array()->items($schema->string()),
            ])->required(),
            'purpose' => $schema->string()->enum(self::PURPOSES)->required(),
            'text' => $schema->string()->required(),
            'sms_text' => $schema->string()->description('До 134 символів'),
            'include_booking_link' => $schema->boolean(),
        ];
    }

    protected function statusText(array $arguments): string
    {
        return (string) __('agent.status.draft_broadcast');
    }

    protected function items(Connection $db, array $arguments): array
    {
        $purpose = $arguments['purpose'] ?? null;

        if (! is_string($purpose) || ! in_array($purpose, self::PURPOSES, true)) {
            throw ToolError::invalid('purpose must be one of '.implode(', ', self::PURPOSES));
        }

        $text = self::string($arguments, 'text', BroadcastText::TEXT_MAX + 1) ?? throw ToolError::invalid('text is required');
        $sms = self::string($arguments, 'sms_text', BroadcastText::SMS_MAX + 1);

        foreach ([[$text, BroadcastText::TEXT_MAX], [$sms, BroadcastText::SMS_MAX]] as [$value, $max]) {
            if ($value !== null && ($problem = BroadcastText::problem($value, $max)) !== null) {
                throw new ToolError($problem, (string) __('agent.tools.broadcast.'.$problem, ['max' => $max]));
            }
        }

        $recipients = [];
        $source = is_array($arguments['recipients'] ?? null) ? $arguments['recipients'] : [];

        foreach ((array) ($source['appointment_refs'] ?? []) as $ref) {
            $appointment = $this->appointment($db, $ref);
            $recipients[$appointment->clientId.':'.$appointment->id] = [
                'client_id' => $appointment->clientId,
                'appointment_id' => $appointment->id,
                'date' => $this->localDate($appointment->startsAt),
                'start' => $this->clock($appointment->startsAt),
            ];
        }

        foreach ((array) ($source['client_refs'] ?? []) as $ref) {
            $id = $this->resolve($db, AgentRefType::Client, $ref);
            $recipients[$id] = $this->clients->visibleTo($this->ctx()->member, $id) !== null ? ['client_id' => $id] : throw ToolError::unknownRef($ref);
        }

        if ($recipients === []) {
            throw ToolError::invalid('recipients: appointment_refs or client_refs are required');
        }

        return [new PlanItem(null, 0, '', PlanItemType::SendBroadcast, array_filter([
            'purpose' => $purpose,
            'text' => $text,
            'sms_text' => $sms,
            'include_booking_link' => self::bool($arguments, 'include_booking_link'),
            'recipients' => array_values($recipients),
        ], static fn (mixed $v): bool => $v !== null))];
    }
}
