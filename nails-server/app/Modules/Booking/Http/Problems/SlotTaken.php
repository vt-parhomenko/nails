<?php

namespace App\Modules\Booking\Http\Problems;

use App\Modules\Booking\Data\SlotOption;
use App\Platform\Http\Problems\ApiProblem;

/**
 * 409 slot_taken (арх. 6.5, 7.5, 7.11): обраний час щойно зайняли або він уже недоступний. Розширення alternatives —
 * до трьох найближчих вільних вікон того самого майстра й послуги (`[{start, end, staff_id}]`, моменти — у зсуві
 * часового поясу тенанта); порожній список — поблизу вільних вікон немає.
 */
final class SlotTaken extends ApiProblem
{
    public const int STATUS = 409;

    public const string CODE = 'slot_taken';

    /**
     * @param  list<SlotOption>  $alternatives
     */
    public function __construct(array $alternatives, string $timezone)
    {
        parent::__construct(self::STATUS, self::CODE, detail: __('booking.slot_taken_detail'), extensions: [
            'alternatives' => self::alternatives($alternatives, $timezone),
        ]);
    }

    /**
     * Розширення alternatives (і для slot_not_offered).
     *
     * @param  list<SlotOption>  $alternatives
     * @return list<array{start: string, end: string, staff_id: string}>
     */
    public static function alternatives(array $alternatives, string $timezone): array
    {
        return array_map(static fn (SlotOption $option): array => [
            'start' => $option->start->setTimezone($timezone)->toIso8601String(),
            'end' => $option->end->setTimezone($timezone)->toIso8601String(),
            'staff_id' => $option->staffId,
        ], $alternatives);
    }
}
