<?php

namespace App\Modules\Booking\Http\Problems;

use App\Modules\Booking\Data\SlotOption;
use App\Platform\Http\Problems\ApiProblem;

/**
 * 409 slot_not_offered (арх. 7.11, 7.13): обраний час вільний, але онлайн-запису на нього немає — серед вікон, які
 * пропонуються клієнту (ущільнення, мінімальний час, горизонт, графік), його немає. На відміну від slot_taken, його
 * ніхто не займав. Розширення alternatives — як у slot_taken: до трьох найближчих вікон, які пропонуються
 * (`[{start, end, staff_id}]`, моменти — у зсуві часового поясу тенанта); порожній список — поблизу вікон немає.
 */
final class SlotNotOffered extends ApiProblem
{
    public const int STATUS = 409;

    public const string CODE = 'slot_not_offered';

    /**
     * @param  list<SlotOption>  $alternatives
     */
    public function __construct(array $alternatives, string $timezone)
    {
        parent::__construct(self::STATUS, self::CODE, detail: __('booking.slot_not_offered_detail'), extensions: [
            'alternatives' => SlotTaken::alternatives($alternatives, $timezone),
        ]);
    }
}
