<?php

namespace App\Modules\Scheduling\Http\Controllers;

use App\Modules\Booking\Contracts\AppointmentSelections;
use App\Modules\Booking\Data\AppointmentSelection;
use App\Modules\Scheduling\Availability\ClientAvailability;
use App\Modules\Scheduling\Http\Requests\AppointmentDaysRequest;
use App\Modules\Scheduling\Http\Requests\AppointmentSlotsRequest;
use App\Modules\Scheduling\Http\Requests\PublicAvailabilityDaysRequest;
use App\Modules\Scheduling\Http\Requests\PublicAvailabilitySlotsRequest;
use App\Modules\Scheduling\Http\Resources\ClientDaysResource;
use App\Modules\Scheduling\Http\Resources\ClientSlotsResource;
use App\Platform\Tenancy\Middleware\TenantFromManageCode;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Вільні вікна для сторінки запису (арх. 7.5, 11.4): GET /api/public/v1/{slug}/availability/days|slots.
 * Тенант — за slug (tenant.slug), аудиторія CLIENT, без автентифікації.
 *
 * Перенесення за посиланням (арх. 11.5; задача 1.3.3): GET /api/public/v1/b/{code}/days|slots — ті самі вікна для
 * послуг і майстра запису (Booking\Contracts\AppointmentSelections), пораховані без самого запису
 * (exclude_appointment_id, арх. 6.2). Тенант і запис — за кодом (tenant.manage_code).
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

    /**
     * Дні з вільними вікнами для перенесення.
     *
     * Як `availability/days`, але для послуг і майстра запису за посиланням і без самого запису: його власний час теж
     * вважається вільним, а ущільнення не тягне вікон до нього. Обмеження: 30 запитів за хвилину з IP на всі адреси
     * `/b/{code}`.
     *
     * @unauthenticated
     *
     * @throws NotFoundHttpException
     */
    public function appointmentDays(AppointmentDaysRequest $request, AppointmentSelections $selections, ClientAvailability $availability): ClientDaysResource
    {
        [$appointmentId, $selection] = self::appointment($request, $selections);
        $range = $request->dateRange();

        return new ClientDaysResource($availability->days(
            $selection->serviceId,
            $selection->addonIds,
            $selection->staffId,
            $range->from->toDateString(),
            $range->to->toDateString(),
            $appointmentId,
        ));
    }

    /**
     * Вільні вікна дня для перенесення.
     *
     * Як `availability/slots`, але для послуг і майстра запису за посиланням і без самого запису. Обраний `start`
     * передається в `POST /b/{code}/reschedule`. Обмеження: 30 запитів за хвилину з IP на всі адреси `/b/{code}`.
     *
     * @unauthenticated
     *
     * @throws NotFoundHttpException
     */
    public function appointmentSlots(AppointmentSlotsRequest $request, AppointmentSelections $selections, ClientAvailability $availability): ClientSlotsResource
    {
        [$appointmentId, $selection] = self::appointment($request, $selections);

        return new ClientSlotsResource($availability->slots(
            $selection->serviceId,
            $selection->addonIds,
            $selection->staffId,
            $request->localDate(),
            $appointmentId,
        ));
    }

    /**
     * Запис за кодом (tenant.manage_code) і його вибір.
     *
     * @return array{string, AppointmentSelection}
     */
    private static function appointment(Request $request, AppointmentSelections $selections): array
    {
        $appointmentId = TenantFromManageCode::appointmentId($request);

        return [$appointmentId, $selections->of($appointmentId) ?? throw new NotFoundHttpException];
    }
}
