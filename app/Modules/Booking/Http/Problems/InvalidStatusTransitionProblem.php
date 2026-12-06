<?php

namespace App\Modules\Booking\Http\Problems;

use App\Modules\Booking\Exceptions\InvalidStatusTransition;
use App\Platform\Http\Problems\ApiProblem;

/**
 * 422 invalid_status_transition (арх. 4.6, 7.11; задача 1.2.5): дію не можна виконати із записом у поточному статусі —
 * недозволений перехід, повтор тієї самої дії чи будь-який шлях із cancelled; або передумова дії (виконати чи
 * «не прийшов» — лише після початку). Розширення appointment_status — поточний статус запису (поле status зайняте
 * HTTP-статусом RFC 9457): застосунок перечитує запис.
 */
final class InvalidStatusTransitionProblem extends ApiProblem
{
    public const int STATUS = 422;

    public const string CODE = 'invalid_status_transition';

    public function __construct(InvalidStatusTransition $e)
    {
        parent::__construct(self::STATUS, self::CODE, detail: __($e->reason), extensions: ['appointment_status' => $e->current->value]);
    }
}
