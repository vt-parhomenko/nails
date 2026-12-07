<?php

namespace App\Modules\Ai\Agent\Tools;

use App\Modules\Scheduling\Contracts\BookingRules;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Connection;

/**
 * get_booking_rules (арх. 8.5.3): правила запису, що діють на дату (дефолт із періодом). Лише читання: голосом правила
 * не змінюються (арх. 8.5.3 [П]).
 */
final class GetBookingRulesTool extends MasterTool
{
    public function __construct(ToolKit $kit, private readonly BookingRules $rules)
    {
        parent::__construct($kit);
    }

    public function name(): string
    {
        return 'get_booking_rules';
    }

    public function description(): string
    {
        return 'Правила онлайн-запису на дату: мінімальний час до запису, горизонт, крок вікон, буфери, ущільнення, підтвердження, «будь-який майстер». Лише читання — змінювати правила голосом не можна, тільки в налаштуваннях застосунку.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'date' => $schema->string()->description('Дата YYYY-MM-DD; без неї — сьогодні'),
        ];
    }

    protected function statusText(array $arguments): string
    {
        return (string) __('agent.status.get_booking_rules');
    }

    protected function run(Connection $db, array $arguments): array
    {
        $date = $this->date($arguments, 'date', false) ?? $this->ctx()->today();
        $rules = $this->rules->forDate($date);

        if ($rules === null) {
            return ['date' => $date, 'rules' => null];
        }

        return [
            'date' => $date,
            'rules' => [
                'min_lead_minutes' => $rules->minLeadMinutes,
                'horizon_days' => $rules->horizonDays,
                'slot_step_minutes' => $rules->slotStepMinutes,
                'buffer_before_min' => $rules->defaultBufferBeforeMin,
                'buffer_after_min' => $rules->defaultBufferAfterMin,
                'compaction' => ['enabled' => $rules->compactionEnabled, 'slots' => $rules->compactionSlots],
                'confirmation' => $rules->confirmationMode->value,
                'any_staff' => $rules->allowAnyStaff,
                'reminders' => ['enabled' => $rules->remindersEnabled, 'time' => $rules->reminderTime],
                'from_period' => $rules->periodId !== null,
            ],
        ];
    }
}
