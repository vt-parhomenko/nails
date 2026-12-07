<?php

namespace App\Modules\Booking\Http\Resources;

use App\Modules\Booking\Data\ManagedAppointment;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Запис за посиланням керування (GET /api/public/v1/b/{code}, відповідь скасування й перенесення, bootstrap сторінки
 * /b/{code}; арх. 7.5, 11.5; задача 1.3.3). Моменти — у зсуві часового поясу тенанта. Імені й телефону клієнта немає.
 *
 * @property-read ManagedAppointment $resource
 */
final class ManagedAppointmentResource extends JsonResource
{
    public function __construct(private readonly ManagedAppointment $appointment)
    {
        parent::__construct($appointment);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $a = $this->appointment;
        $contacts = $a->contacts;

        return [
            /** Публічний ідентифікатор запису (UID події в календарі). */
            'public_id' => $a->publicId,
            /**
             * `pending` — чекає підтвердження майстра, `confirmed` — підтверджено, `cancelled` — скасовано, `declined` —
             * майстер відхилив, `completed` — візит відбувся, `no_show` — візит не відбувся.
             */
            'status' => $a->status->value,
            /** @format date-time */
            'starts_at' => $this->moment($a->startsAt),
            /** @format date-time */
            'ends_at' => $this->moment($a->endsAt),
            /** Часовий пояс IANA тенанта. */
            'timezone' => $a->timezone,
            /** Основна послуга чи комбо (назва — як під час запису). */
            'service' => [
                'id' => $a->serviceId,
                'name' => $a->serviceName,
            ],
            /** Додаткові послуги. */
            'addons' => collect($a->addons)->map(fn (array $addon): array => [
                'id' => $addon['id'],
                'name' => $addon['name'],
            ])->values()->all(),
            /** Майстер запису; `display_name` — `null`, якщо майстра вже немає. */
            'staff' => [
                'id' => $a->staffId,
                'display_name' => $a->staffName,
            ],
            /** Студія: показувати майстра. */
            'show_staff' => $a->isStudio,
            /** Тривалість запису, хв. */
            'total_duration_min' => $a->durationMin,
            /** Ціна в копійках. */
            'total_price_amount' => $a->priceAmount,
            'currency' => $a->currency,
            /** Скасувати онлайн: запис активний і ще не почався (інакше — лише через майстра). */
            'can_cancel' => $a->canChange,
            /** Перенести онлайн на інший вільний час: ті самі послуги й майстер, правила — як на сторінці запису. */
            'can_reschedule' => $a->canChange,
            'tenant' => [
                'name' => $a->tenantName,
                /** Сторінка запису майстра (той самий хост): «Записатися знову». */
                'booking_path' => '/'.$a->tenantSlug.'/book',
            ],
            /** Публічні контакти майстра (незаповнене — `null`): «Зв'язатися з майстром». */
            'contacts' => [
                'phone' => $contacts->phone,
                'instagram' => $contacts->instagramUsername === null ? null : [
                    'username' => $contacts->instagramUsername,
                    'url' => $contacts->instagramUrl(),
                ],
                // Посилання — лише viber:// чи https:// (javascript: тощо в href не потрапляє).
                'viber' => $contacts->viberUrl === null || preg_match('#^(viber://|https://)#i', $contacts->viberUrl) !== 1
                    ? null
                    : ['url' => $contacts->viberUrl],
            ],
        ];
    }

    private function moment(CarbonImmutable $moment): string
    {
        return $moment->setTimezone($this->appointment->timezone)->toIso8601String();
    }
}
