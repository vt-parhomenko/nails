<?php

namespace App\Modules\Booking\Http\Resources;

use App\Modules\Booking\Data\BookedAppointment;
use App\Modules\Booking\Support\ManageCode;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * 201 на POST /api/public/v1/{slug}/bookings (арх. 7.5, 11.4 «Готово»). Моменти — у зсуві часового поясу тенанта.
 *
 * @property-read BookedAppointment $resource
 */
final class PublicBookingResource extends JsonResource
{
    public function __construct(private readonly BookedAppointment $booking)
    {
        parent::__construct($booking);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            /** Публічний ідентифікатор запису (внутрішній `id` назовні не віддається). */
            'public_id' => $this->booking->publicId,
            /** `confirmed` — «Ви записані!»; `pending` — «Запит надіслано — майстер підтвердить». */
            'status' => $this->booking->status->value,
            /** @format date-time */
            'starts_at' => $this->moment($this->booking->startsAt),
            /** @format date-time */
            'ends_at' => $this->moment($this->booking->endsAt),
            'timezone' => $this->booking->timezone,
            /** Майстер запису; для «будь-якого вільного» — той, кого призначено. */
            'staff' => [
                'id' => $this->booking->staffId,
                'display_name' => $this->booking->staffName,
            ],
            /** Основна послуга чи комбо. */
            'service' => [
                'id' => $this->booking->serviceId,
                'name' => $this->booking->serviceName,
            ],
            /** Обрані додаткові послуги. */
            'addons' => $this->booking->addons,
            /** Тривалість запису (послуга чи комбо + додаткові) у майстра, хв. */
            'total_duration_min' => $this->booking->durationMin,
            /** Ціна в копійках. */
            'total_price_amount' => $this->booking->priceAmount,
            'currency' => $this->booking->currency,
            /**
             * Посилання «Змінити час» і «Скасувати запис» (`/b/{code}`, діє до кінця візиту + 7 днів). Показується лише
             * у цій відповіді (і в її повторі з тим самим Idempotency-Key).
             */
            'manage_url' => ManageCode::url($this->booking->manageCode),
            /** Посилання «Отримувати нагадування в Telegram» — з етапу 2, коли в майстра є бот; поки завжди `null`. */
            'telegram_link' => null,
        ];
    }

    private function moment(CarbonImmutable $moment): string
    {
        return $moment->setTimezone($this->booking->timezone)->toIso8601String();
    }
}
