<?php

namespace App\Modules\Scheduling\Http\Controllers;

use App\Modules\Scheduling\Availability\ClientAvailability;
use App\Modules\Scheduling\Http\Requests\PublicAvailabilityDaysRequest;
use App\Modules\Scheduling\Http\Requests\PublicAvailabilitySlotsRequest;
use App\Modules\Scheduling\Http\Resources\ClientDaysResource;
use App\Modules\Scheduling\Http\Resources\ClientSlotsResource;
use Dedoc\Scramble\Attributes\Group;

/**
 * Вільні вікна для сторінки запису (арх. 7.5, 11.4): GET /api/public/v1/{slug}/availability/days|slots.
 * Тенант — за slug (tenant.slug), аудиторія CLIENT, без автентифікації.
 */
#[Group('Public booking')]
final class PublicAvailabilityController
{
    /**
     * Дні з вільними вікнами.
     *
     * Для календаря сторінки запису: дати періоду `from`–`to` (до 62 днів), де для вибору (послуга чи комбо,
     * додаткові) і майстра — або «будь-якого вільного» — є хоча б одне вікно з урахуванням мінімального часу до
     * запису, горизонту й ущільнення. Обмеження: 60 запитів за хвилину з IP на тенанта.
     *
     * @unauthenticated
     */
    public function days(PublicAvailabilityDaysRequest $request, ClientAvailability $availability): ClientDaysResource
    {
        $range = $request->dateRange();

        return new ClientDaysResource($availability->days(
            $request->serviceId(),
            $request->addonIds(),
            $request->staffId(),
            $range->from->toDateString(),
            $range->to->toDateString(),
        ));
    }

    /**
     * Вільні вікна дня.
     *
     * Час початку й кінця кожного вікна в зсуві часового поясу тенанта — уже після мінімального часу до запису й
     * ущільнення (клієнт бачить лише N вікон, найближчих до наявних записів). Для комбо й додаткових послуг кожне
     * вікно вміщує весь запис. Обраний `start` передається в `POST /bookings`. Обмеження: 60 запитів за хвилину з
     * IP на тенанта.
     *
     * @unauthenticated
     */
    public function slots(PublicAvailabilitySlotsRequest $request, ClientAvailability $availability): ClientSlotsResource
    {
        return new ClientSlotsResource($availability->slots($request->serviceId(), $request->addonIds(), $request->staffId(), $request->localDate()));
    }
}
