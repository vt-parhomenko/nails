<?php

use App\Modules\Scheduling\Enums\ConfirmationMode;
use App\Modules\Scheduling\Support\BookingRulesTimeline;

/*
 * Ефективні правила запису на дату (задача 1.2.3, арх. 4.4, 6.1): дефолт, поверх якого накладено непорожні поля
 * періоду, що містить дату; null у періоді — «успадкувати»; нагадування — лише з дефолту.
 */

/**
 * @return array<string, int|bool|string|null>
 */
function defaultRuleValues(array $overrides = []): array
{
    return array_replace([
        'min_lead_minutes' => 120,
        'horizon_days' => 60,
        'slot_step_minutes' => null,
        'default_buffer_before_min' => 0,
        'default_buffer_after_min' => 10,
        'compaction_enabled' => true,
        'compaction_slots' => 3,
        'confirmation_mode' => 'auto',
        'allow_any_staff' => false,
        'reminders_enabled' => true,
        'reminder_time' => '18:00',
    ], $overrides);
}

/**
 * Період: лише задані поля, решта — null (успадкувати).
 *
 * @param  array<string, int|bool|string|null>  $values
 * @return array{id: string, date_from: string, date_to: string|null, values: array<string, int|bool|string|null>}
 */
function rulesPeriod(string $id, string $from, ?string $to, array $values): array
{
    $all = array_fill_keys([
        'min_lead_minutes', 'horizon_days', 'slot_step_minutes', 'default_buffer_before_min', 'default_buffer_after_min',
        'compaction_enabled', 'compaction_slots', 'confirmation_mode', 'allow_any_staff',
    ], null);

    return ['id' => $id, 'date_from' => $from, 'date_to' => $to, 'values' => array_replace($all, $values)];
}

it('takes the defaults on a date outside every period', function () {
    $rules = (new BookingRulesTimeline(defaultRuleValues(), [rulesPeriod('p1', '2026-12-24', '2026-12-31', ['horizon_days' => 7])]))->for('2026-12-23');

    expect($rules->minLeadMinutes)->toBe(120)
        ->and($rules->horizonDays)->toBe(60)
        ->and($rules->slotStepMinutes)->toBeNull()
        ->and($rules->defaultBufferAfterMin)->toBe(10)
        ->and($rules->confirmationMode)->toBe(ConfirmationMode::Auto)
        ->and($rules->periodId)->toBeNull();
});

it('overrides only the fields the period sets and inherits the rest', function () {
    $timeline = new BookingRulesTimeline(defaultRuleValues(), [
        rulesPeriod('p1', '2026-12-24', '2026-12-31', [
            'horizon_days' => 7, 'confirmation_mode' => 'manual', 'compaction_enabled' => false, 'default_buffer_after_min' => 0,
        ]),
    ]);

    foreach (['2026-12-24', '2026-12-28', '2026-12-31'] as $date) {
        $rules = $timeline->for($date);

        expect($rules->horizonDays)->toBe(7)
            ->and($rules->confirmationMode)->toBe(ConfirmationMode::Manual)
            // false і 0 — значення, а не «успадкувати».
            ->and($rules->compactionEnabled)->toBeFalse()
            ->and($rules->defaultBufferAfterMin)->toBe(0)
            ->and($rules->minLeadMinutes)->toBe(120)
            ->and($rules->compactionSlots)->toBe(3)
            ->and($rules->periodId)->toBe('p1');
    }

    expect($timeline->for('2027-01-01')->horizonDays)->toBe(60);
});

it('keeps an open-ended period in force and takes the right period among several', function () {
    $timeline = new BookingRulesTimeline(defaultRuleValues(), [
        rulesPeriod('summer', '2027-06-01', '2027-08-31', ['min_lead_minutes' => 1440]),
        rulesPeriod('new-rules', '2027-09-01', null, ['min_lead_minutes' => 60, 'slot_step_minutes' => 30]),
    ]);

    expect($timeline->for('2027-05-31')->minLeadMinutes)->toBe(120)
        ->and($timeline->for('2027-07-15')->minLeadMinutes)->toBe(1440)
        ->and($timeline->for('2027-07-15')->slotStepMinutes)->toBeNull()
        ->and($timeline->for('2028-03-01')->minLeadMinutes)->toBe(60)
        ->and($timeline->for('2028-03-01')->slotStepMinutes)->toBe(30)
        ->and($timeline->for('2028-03-01')->periodId)->toBe('new-rules');
});

it('inherits the slot step of the defaults when the period leaves it empty', function () {
    $timeline = new BookingRulesTimeline(defaultRuleValues(['slot_step_minutes' => 30]), [
        rulesPeriod('p1', '2026-12-24', '2026-12-31', ['horizon_days' => 7]),
    ]);

    expect($timeline->for('2026-12-25')->slotStepMinutes)->toBe(30);
});

it('always takes reminders from the defaults', function () {
    $rules = (new BookingRulesTimeline(defaultRuleValues(['reminders_enabled' => false, 'reminder_time' => '19:30']), [
        rulesPeriod('p1', '2026-12-24', null, ['horizon_days' => 7]),
    ]))->for('2026-12-25');

    expect($rules->remindersEnabled)->toBeFalse()->and($rules->reminderTime)->toBe('19:30');
});

it('reports the largest horizon of the defaults and the periods', function () {
    expect((new BookingRulesTimeline(defaultRuleValues(), [rulesPeriod('p1', '2026-12-24', null, ['horizon_days' => 7])]))->maxHorizonDays())->toBe(60)
        ->and((new BookingRulesTimeline(defaultRuleValues(), [rulesPeriod('p1', '2026-12-24', null, ['horizon_days' => 90])]))->maxHorizonDays())->toBe(90);
});
