<?php

namespace App\Modules\Booking\Http\Requests;

use App\Modules\Booking\Data\AppointmentReschedule;
use App\Modules\Scheduling\Data\AvailabilityQuery;
use App\Modules\Scheduling\Enums\Audience;
use App\Platform\Http\Middleware\RequireIfMatch;
use App\Platform\Support\IsoMoment;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * POST /api/v1/appointments/{id}/reschedule (арх. 7.4; задача 1.2.5): новий час, за потреби — інший майстер і послуги.
 */
final class RescheduleAppointmentRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Новий початок, ISO 8601 з будь-яким зсувом. */
            'start' => ['required', 'string', 'regex:'.IsoMoment::PATTERN],
            /** Інший майстер (лише власник). Без нього — той самий. */
            'staff_id' => ['nullable', 'uuid'],
            /** Інша основна послуга чи комбо; разом з нею — `addon_ids`. Без неї послуги не змінюються. */
            'service_id' => ['nullable', 'uuid'],
            /** Додаткові послуги до `service_id`, до 10. */
            'addon_ids' => ['nullable', 'array', 'max:'.AvailabilityQuery::MAX_ADDONS],
            'addon_ids.*' => ['uuid', 'distinct'],
            /** Підтвердження часу поза графіком майстра. */
            'outside_hours' => ['nullable', 'boolean'],
            /** «Повідомити клієнта» (зберігається; повідомлення — з етапу 2). */
            'notify_client' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['start.regex' => (string) __('validation.custom.start.iso8601')];
    }

    /**
     * @return list<Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if (! $validator->errors()->has('addon_ids') && $this->filled('addon_ids') && ! $this->filled('service_id')) {
                    $validator->errors()->add('addon_ids', __('appointments.addons_need_service'));
                }

                $start = $this->input('start');

                if (! $validator->errors()->has('start') && (! is_string($start) || IsoMoment::parse($start) === null)) {
                    $validator->errors()->add('start', __('validation.custom.start.iso8601'));
                }
            },
        ];
    }

    public function staffId(): ?string
    {
        $staff = $this->validated('staff_id');

        return is_string($staff) ? strtolower($staff) : null;
    }

    public function reschedule(): AppointmentReschedule
    {
        $serviceId = $this->validated('service_id');
        $addonIds = $this->validated('addon_ids') ?? [];

        return new AppointmentReschedule(
            start: CreateAppointmentRequest::start($this->string('start')->toString()),
            audience: Audience::Staff,
            staffId: $this->staffId(),
            serviceId: is_string($serviceId) ? strtolower($serviceId) : null,
            addonIds: is_string($serviceId)
                ? array_values(array_map(static fn (mixed $id): string => strtolower((string) $id), is_array($addonIds) ? $addonIds : []))
                : null,
            outsideHoursConfirmed: $this->boolean('outside_hours'),
            notifyClient: $this->boolean('notify_client'),
            expectedVersion: RequireIfMatch::optionalVersion($this),
        );
    }
}
