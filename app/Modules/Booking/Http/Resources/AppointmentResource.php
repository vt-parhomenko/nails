<?php

namespace App\Modules\Booking\Http\Resources;

use App\Modules\Booking\Models\Appointment;
use App\Modules\Booking\Models\AppointmentItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Запис у API майстра (арх. 4.6, 7.4). Моменти — у зсуві часового поясу тенанта, гроші — копійки + currency.
 *
 * id — внутрішній uuid: API майстра автентифіковане й тенантне. Назовні (сторінки клієнтів, Telegram) віддаються
 * лише public_id і manage-код (арх. 4.0).
 *
 * @property-read Appointment $resource
 */
final class AppointmentResource extends JsonResource
{
    public function __construct(
        private readonly Appointment $appointment,
        private readonly AppointmentPresentation $presentation,
    ) {
        parent::__construct($appointment);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $appointment = $this->appointment;
        $client = $this->presentation->client($appointment->client_id);

        return [
            'id' => $appointment->id,
            'staff_id' => $appointment->staff_id,
            'status' => $appointment->status,
            'source' => $appointment->source,
            /** @format date-time */
            'starts_at' => $this->presentation->moment($appointment->starts_at),
            /** @format date-time */
            'ends_at' => $this->presentation->moment($appointment->ends_at),
            /** Буфер до запису, хв: час майстра зайнято з `starts_at − buffer_before_min`. */
            'buffer_before_min' => $appointment->buffer_before_min,
            /** Буфер після запису, хв: час майстра зайнято до `ends_at + buffer_after_min`. */
            'buffer_after_min' => $appointment->buffer_after_min,
            /** Клієнт, як його записав майстер; `null`, якщо клієнта не видно. */
            'client' => $client === null ? null : [
                'id' => $client->id,
                'display_name' => $client->displayName,
                /** Телефон у форматі E.164. */
                'phone' => $client->phoneE164,
            ],
            /** Ім'я з форми запису на момент запису (арх. 4.5). */
            'client_name_snapshot' => $appointment->client_name_snapshot,
            'items' => $appointment->items->map(static fn (AppointmentItem $item): array => [
                'service_id' => $item->service_id,
                'name' => $item->name_snapshot,
                'kind' => $item->kind,
                'duration_min' => $item->duration_min,
                /** Ціна в копійках. */
                'price_amount' => $item->price_amount,
            ])->values()->all(),
            'total_duration_min' => $appointment->total_duration_min,
            /** Сума в копійках. */
            'total_price_amount' => $appointment->total_price_amount,
            /** Фактична сума виконаного запису в копійках. */
            'final_price_amount' => $appointment->final_price_amount,
            'currency' => $this->presentation->currency,
            'client_comment' => $appointment->client_comment,
            'staff_note' => $appointment->staff_note,
            /** Версія для `If-Match` у змінах запису (арх. 7.1). */
            'version' => $appointment->version,
        ];
    }
}
