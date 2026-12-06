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
     * Для календаря сторінки запису: дати періоду `from`–`to` (до 62 днів), де для послуги й майстра є хоча б одне
     * вікно з урахуванням мінімального часу до запису й горизонту. Обмеження: 60 запитів за хвилину з IP на тенанта.
     *
     * @unauthenticated
     */
    public function days(PublicAvailabilityDaysRequest $request, ClientAvailability $availability): ClientDaysResource
    {
        $range = $request->dateRange();

        return new ClientDaysResource($availability->days(
            $request->serviceId(),
            $request->staffId(),
            $range->from->toDateString(),
            $range->to->toDateString(),
        ));
    }

    /**
     * Вільні вікна дня.
     *
     * Час початку й кінця кожного вікна в зсуві часового поясу тенанта. Обраний `start` передається в
     * `POST /bookings`. Обмеження: 60 запитів за хвилину з IP на тенанта.
     *
     * @unauthenticated
     */
    public function slots(PublicAvailabilitySlotsRequest $request, ClientAvailability $availability): ClientSlotsResource
    {
        return new ClientSlotsResource($availability->slots($request->serviceId(), $request->staffId(), $request->localDate()));
    }
}
